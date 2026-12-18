<?php
// Isolated tests only: SQLite in memory, no real Redis, HTTP, CF or subscriber accounts.
if (PHP_SAPI !== 'cli') exit(1);
use App\Http\Controllers\V1\Server\UniProxyController;
use App\Models\Server;
use App\Services\DeviceStateService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Http, Route, Cache};
use Illuminate\Support\Carbon;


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
ok(DB::connection()->getDriverName()==='sqlite' && DB::connection()->getDatabaseName()===':memory:' && Cache::getStore() instanceof Illuminate\Cache\ArrayStore,'memory-only stores');
Http::preventStrayRequests();
DB::unprepared(<<<'SQL'
CREATE TABLE v2_server (id INTEGER PRIMARY KEY, type TEXT, code TEXT, enabled INTEGER, group_ids TEXT, parent_id INTEGER);
CREATE TABLE cf_domains (id INTEGER PRIMARY KEY, xboard_server_id INTEGER);
CREATE TABLE v2_user (id INTEGER PRIMARY KEY, group_id INTEGER, uuid TEXT, u INTEGER DEFAULT 0, d INTEGER DEFAULT 0, transfer_enable INTEGER DEFAULT 100, expired_at INTEGER, banned INTEGER DEFAULT 0, speed_limit INTEGER, device_limit INTEGER);
INSERT INTO v2_server VALUES (17,'vless','cf-xb-3',1,'["1"]',NULL),(18,'vless','ordinary',1,'["1"]',NULL),(19,'vless','cf-xb-4',1,'["1"]',NULL);
INSERT INTO cf_domains VALUES (3,17);
SQL);
for ($i=1; $i<=40; $i++) DB::table('v2_user')->insert(['id'=>$i,'group_id'=>1,'uuid'=>sprintf('00000000-1111-4222-8333-%012d',$i),'speed_limit'=>10,'device_limit'=>3]);
$controller = new UniProxyController(new DeviceStateService());
$get = function ($id=17, $enc='gzip, br', $tag='', $path='/api/v2/server/user', $accept='application/json') use ($controller) {
    $req=Request::create($path, 'GET');
    $req->headers->set('Accept', $accept);
    $req->headers->set('Accept-Encoding', $enc);
    $req->headers->set('If-None-Match', $tag);
    $req->attributes->set('node_info',Server::findOrFail($id));
    return $controller->user($req);
};
$route=Route::getRoutes()->match(Request::create('/api/v2/server/user','GET'));
ok(in_array('server.v2',$route->gatherMiddleware(),true),'same authenticated route');
$plain=$get(enc:'identity');$zip=$get();
ok($zip->headers->get('Content-Encoding')==='gzip' && $zip->headers->get('Vary')==='Accept-Encoding'
    && $zip->headers->hasCacheControlDirective('no-store'), 'compressed response is private and varies by encoding');
ok(gzdecode($zip->getContent())===$plain->getContent() && strlen($zip->getContent())<strlen($plain->getContent()), 'identical user data, fewer bytes');
ok($get(tag:$zip->headers->get('ETag'))->getStatusCode()===304 && $get(tag:$plain->headers->get('ETag'))->getStatusCode()===304,'both validators work');
foreach ([$get(18), $get(19), $get(enc:'gzip;q=0, br'), $get(enc:''), $get(path:'/api/v1/server/user'), $get(accept:'*/*')] as $resp) {
    ok(!$resp->headers->has('Content-Encoding') && $resp->getContent()===$plain->getContent(),'ordinary, unlinked, opt-out, older requests unchanged');
}
$ordinaryBeforeBan=$get(18);
DB::table('v2_user')->where('id',1)->update(['banned'=>1]);
$ordinaryAfterBan=$get(18);
$ordinaryBeforeUsers=json_decode($ordinaryBeforeBan->getContent(),true)['users']??[];
$ordinaryAfterUsers=json_decode($ordinaryAfterBan->getContent(),true)['users']??[];
ok(count($ordinaryBeforeUsers)===40 && count($ordinaryAfterUsers)===39,
    'ordinary user list bypasses the CF snapshot cache');
$next=$get(tag:$zip->headers->get('ETag'));
ok($next->getStatusCode()===304, 'CF cache remains bounded during its short freshness window');
Carbon::setTestNow(now()->addSeconds(31));
$next=$get(tag:$zip->headers->get('ETag'));
Carbon::setTestNow();
ok($next->getStatusCode()===200 && count(json_decode(gzdecode($next->getContent()),true)['users'])===39,'revocation changes validator and removes banned user');
DB::table('v2_user')->update(['banned'=>1]);
Carbon::setTestNow(now()->addSeconds(62));
$empty=$get();
Carbon::setTestNow();ok(!$empty->headers->has('Content-Encoding') && $empty->getContent()==='{"users":[]}', 'empty authorized set remains empty');
