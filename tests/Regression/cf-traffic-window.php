<?php
// Isolated tests only: SQLite in memory, no real Redis, HTTP, CF or subscriber accounts.
if (PHP_SAPI !== 'cli') exit(1);
use App\Http\Controllers\V2\Server\ServerController;
use App\Models\Server;
use App\Services\CfTrafficWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Http, Redis, Route, Cache};
use Plugin\CfNodeManager\Services\CloudflareClient;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function ($app) {
    $app['config']->set([
        'app.env' => 'testing', 'app.key' => 'base64:' . base64_encode(str_repeat('x', 32)),
        'database.default' => 'sqlite', 'database.connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']],
        'cache.default' => 'array', 'cache.stores.redis' => ['driver' => 'array'], 'session.driver' => 'array',
        'logging.default' => 'null', 'queue.default' => 'sync', 'v2board.server_token' => 'fixture-only',
    ]);
});
$app->make(Kernel::class)->bootstrap();
function ok(bool $condition, string $name): void {
    if (!$condition) throw new RuntimeException($name);
    echo "[OK] $name\n";
}
function fails(callable $fn, int $status): bool {
    try { $fn(); } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) { return $e->getStatusCode() === $status; }
    return false;
}
ok(DB::connection()->getDriverName()==='sqlite' && DB::connection()->getDatabaseName()===':memory:' && Cache::getStore() instanceof Illuminate\Cache\ArrayStore,'memory-only stores');
Http::preventStrayRequests();
$redis = new class {
    public bool $fail = false;
    public array $checked = [];
    public function sadd($key, ...$ids) {
        if ($this->fail) throw new RuntimeException('simulated Redis outage');
        if ($key !== 'traffic:pending_check') throw new RuntimeException('unexpected Redis call');
        foreach ($ids as $id) $this->checked[$id] = true;
    }
};
Redis::swap($redis);
DB::unprepared(<<<'SQL'
CREATE TABLE v2_server (id INTEGER PRIMARY KEY, type TEXT, code TEXT, group_ids TEXT, enabled INTEGER, rate REAL, rate_time_enable INTEGER, rate_time_ranges TEXT, u INTEGER DEFAULT 0, d INTEGER DEFAULT 0, updated_at TEXT);
CREATE TABLE cf_domains (id INTEGER PRIMARY KEY, xboard_server_id INTEGER);
CREATE TABLE v2_user (id INTEGER PRIMARY KEY, group_id INTEGER, u INTEGER DEFAULT 0, d INTEGER DEFAULT 0, t INTEGER, last_reset_at INTEGER, updated_at INTEGER);
CREATE TABLE v2_meter_batch (source TEXT, batch_id TEXT, digest TEXT, created_at TEXT, updated_at TEXT, UNIQUE(source, batch_id));
CREATE TABLE v2_stat_user (id INTEGER PRIMARY KEY, user_id INTEGER, server_rate REAL, record_at INTEGER, record_type TEXT, u INTEGER, d INTEGER, created_at INTEGER, updated_at INTEGER, UNIQUE(user_id, server_rate, record_at));
CREATE TABLE v2_stat_server (id INTEGER PRIMARY KEY, server_id INTEGER, server_type TEXT, record_at INTEGER, record_type TEXT, u INTEGER, d INTEGER, created_at INTEGER, updated_at INTEGER, UNIQUE(server_id, server_type, record_at));
INSERT INTO v2_server(id,type,code,group_ids,enabled,rate,rate_time_enable,rate_time_ranges) VALUES (17,'vless','cf-xb-3','["1"]',1,1,1,'[{"start":"23:00","end":"23:59","rate":2}]');
INSERT INTO cf_domains VALUES (3,17);
INSERT INTO v2_user(id,group_id) VALUES (7,1),(8,1),(9,2);
SQL);
$day = Carbon\CarbonImmutable::now('Asia/Shanghai')->startOfDay();
$start = $day->timestamp - 600;
$make = static fn($start,$id) => 'cfw1-'.$start.'-600-'.str_repeat($id,32);
$id = $make($start, 'a'); $node = Server::findOrFail(17);
$rows = [7=>[11,21],8=>[4,8]];
$send = static function ($id, $rows) use ($node) {
    $request=Request::create('/api/v2/server/cf-traffic','POST', ['batch'=>$id,'traffic'=>$rows]);
    $request->attributes->set('node_info',$node);
    return (new ServerController())->trafficWindow($request);
};
$route = Route::getRoutes()->match(Request::create('/api/v2/server/cf-traffic','POST'));
ok(in_array('server.v2',$route->gatherMiddleware(),true) && $route->getActionMethod()==='trafficWindow','authenticated route');
$cacheKey=App\Utils\CacheKey::get('SERVER_VLESS_ONLINE_USER',17); Cache::put($cacheKey,37,300);
DB::table('v2_user')->where('id',8)->update(['last_reset_at'=>$day->timestamp]);
$ack=$send($id,$rows);
ok($ack->getData(true)['status']==='success' && $ack->getData(true)['data']['batch']===$id && $ack->headers->get('X-Traffic-Ack')===$id,'ACK identifies committed batch');
$send($id,array_reverse($rows,true));
$user=DB::table('v2_user')->find(7);
ok($user->u==22 && $user->d==42 && DB::table('v2_meter_batch')->count()===1,'retry and reordered keys bill once at window rate');
ok(DB::table('v2_user')->find(8)->d===0 && DB::table('v2_stat_user')->where('user_id',8)->value('d')===16,'previous window does not charge after reset');
$stat=DB::table('v2_stat_server')->first();
ok($stat->record_at===$day->subDay()->timestamp && $stat->u===15 && $stat->d===29 && DB::table('v2_stat_user')->value('record_at')===$stat->record_at,'23:50 belongs to previous day, raw node bytes separate from quota');
ok(Cache::get($cacheKey)===37 && isset($redis->checked[7]),'online unchanged, pending quota check preserved');
ok(fails(fn()=>$send($id,[7=>[12,21]]),409),'id collision rejected');
ok(fails(fn()=>$send($make($start+1,'b'),$rows),422) && fails(fn()=>$send($make(intdiv(time(),600)*600,'b'),$rows),422) && fails(fn()=>$send($id,[]),422),'unaligned, open and empty windows rejected');
$foreign=clone $node;$foreign->code='ordinary';ok(fails(fn()=>CfTrafficWindow::accept($foreign,$id,$rows),403),'non-CF node rejected');
DB::unprepared("CREATE TRIGGER broken BEFORE UPDATE ON v2_stat_server BEGIN SELECT RAISE(ABORT,'fail before commit'); END;");
try { $send($make($start,'b'),$rows); throw new RuntimeException('missing rollback'); } catch (Illuminate\Database\QueryException $e) {}
DB::unprepared('DROP TRIGGER broken');
ok(DB::table('v2_user')->find(7)->u===22 && DB::table('v2_meter_batch')->count()===1 && DB::table('v2_stat_user')->where('user_id',7)->value('u')===22,'stat error rolls back quota, user stats and receipt');
$redis->fail=true;
try {$send($make($start,'b'),$rows); throw new RuntimeException('missing failure');} catch (RuntimeException $e) { if ($e->getMessage()!=='simulated Redis outage') throw $e; }
$redis->fail=false;$send($make($start,'b'),$rows);
ok(DB::table('v2_user')->find(7)->u===44 && DB::table('v2_meter_batch')->count()===2 && DB::table('v2_server')->find(17)->u===30,'post-commit failure replays receipt, not counters');
// A second CF node may report the same user and even the same batch ID independently.
DB::unprepared("INSERT INTO v2_server(id,type,code,group_ids,enabled,rate) VALUES (18,'vless','cf-xb-4','[1]',1,1); INSERT INTO cf_domains VALUES (4,18);");
$other=Server::findOrFail(18);
$otherRows=[7=>[10,11],9=>[12,13],99=>[14,15]];
CfTrafficWindow::accept($other,$id,$otherRows);
CfTrafficWindow::accept($other,$id,$otherRows);
ok(DB::table('v2_user')->find(7)->u===54 && DB::table('v2_user')->find(7)->d===95
    && DB::table('v2_server')->find(18)->u===36 && DB::table('v2_meter_batch')->count()===3,
    'same user on two nodes: independent receipts, combined quota, no duplicate charge');
ok(DB::table('v2_user')->find(9)->u===0 && !DB::table('v2_stat_user')->whereIn('user_id',[9,99])->exists(),
    'reassigned or deleted users retain raw node bytes only');
DB::table('cf_domains')->where('id',4)->update(['xboard_server_id'=>17]);
ok(fails(fn()=>CfTrafficWindow::accept($other,$make($start,'c'),$otherRows),403), 'stale CF association rejected');
$bound = false; $uploads=[];
Http::fake(function ($req) use (&$bound,&$uploads) {
    if ($req->method()==='GET') return Http::response(['success'=>true,'result'=>['bindings'=>$bound?[['type'=>'durable_object_namespace','name'=>'XB_METER','class_name'=>'TrafficWindow']]:[]]]);
    $uploads[] = $req->body(); $bound = true;
    return Http::response(['success'=>true,'result'=>['id'=>'test']]);
});
$client = new CloudflareClient('fixture');
for($i=0;$i<2;$i++) $client->uploadWorker('fixture','fixture','export default {}', [['type'=>'durable_object_namespace','name'=>'XB_METER','class_name'=>'TrafficWindow']]);
ok(str_contains($uploads[0],'"new_sqlite_classes":["TrafficWindow"]') && !str_contains($uploads[1],'"migrations"'),'first migration only, including retries after partial deployment');
