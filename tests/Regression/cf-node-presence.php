<?php
// CLI only. Pass a disposable local Redis port; never inherit the site's Redis or database.
if (PHP_SAPI !== 'cli') exit(1);

use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Http\Controllers\V2\Server\ServerController;
use App\Jobs\TrafficFetchJob;
use App\Models\Server;
use App\Services\{CfNodePresence, ServerService};
use App\Utils\CacheKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Bus, Cache, DB, Http, Redis};
use Plugin\CfNodeManager\Services\XboardNodeManager;

$port = (int) ($argv[1] ?? 0);
if ($port < 1024 || $port > 65535 || $port === 6379) {
    fwrite(STDERR, "Usage: php tests/Regression/cf-node-presence.php <isolated-local-redis-port>\n");
    exit(2);
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function ($app) use ($port) {
    $redis = ['host' => '127.0.0.1', 'port' => $port, 'database' => 0, 'timeout' => 2];
    $app['config']->set([
        'app.env' => 'testing', 'app.key' => 'base64:' . base64_encode(str_repeat('x', 32)),
        'database.default' => 'sqlite', 'database.connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:']],
        'database.redis' => ['client' => 'phpredis', 'options' => ['prefix' => 'test:' . bin2hex(random_bytes(8)) . ':'],
            'default' => $redis, 'cache' => $redis],
        'cache.default' => 'array', 'cache.stores.redis' => ['driver' => 'array'], 'session.driver' => 'array',
        'queue.default' => 'sync', 'logging.default' => 'null', 'v2board.server_push_interval' => 120,
    ]);
});
$app->make(Kernel::class)->bootstrap();
function verify(bool $ok, string $description): void
{
    if (!$ok) throw new RuntimeException($description);
    echo "[OK] $description\n";
}
function reportNode(Server $node, array $data): void
{
    $request = Request::create('/api/v2/server/report', 'POST', $data);
    $request->attributes->set('node_info', $node);
    if ((new ServerController())->report($request)->getStatusCode() !== 200) throw new RuntimeException('report failed');
}
verify(DB::connection()->getDatabaseName() === ':memory:' && Cache::getStore() instanceof Illuminate\Cache\ArrayStore
    && Redis::connection()->client()->getPort() === $port, 'isolated stores');
Bus::fake();
Http::preventStrayRequests();
DB::unprepared(<<<'SQL'
CREATE TABLE v2_settings (name TEXT, value TEXT);
CREATE TABLE v2_user (id INTEGER PRIMARY KEY, online_count INTEGER, last_online_at TEXT, updated_at INTEGER);
INSERT INTO v2_user(id) VALUES (7),(8),(9);
CREATE TABLE v2_server_group (id INTEGER PRIMARY KEY, name TEXT);
CREATE TABLE v2_server (id INTEGER PRIMARY KEY, type TEXT, code TEXT, enabled INTEGER DEFAULT 1, parent_id INTEGER,
    group_ids TEXT DEFAULT '[]', rate REAL DEFAULT 1, sort INTEGER, updated_at TEXT);
INSERT INTO v2_server(id, type, code) VALUES (17,'vless','cf-xb-3'),(18,'vless','cf-xb-4'),(19,'vless','standard'),(20,'vless','cf-xb-5');
SQL);
$a = Server::findOrFail(17);
$b = Server::findOrFail(18);
$ordinary = Server::findOrFail(19);
$unlinked = Server::findOrFail(20);
verify(!CfNodePresence::forNode($ordinary) && !CfNodePresence::forNode($unlinked), 'no plugin table required');
DB::unprepared('CREATE TABLE cf_domains (id INTEGER PRIMARY KEY, xboard_server_id INTEGER); INSERT INTO cf_domains VALUES (3,17),(4,18);');
Cache::memo()->forget('cf:presence:v1:bindings');
verify(!CfNodePresence::forNode($unlinked), 'reserved code without a reverse link is not managed');
$onlineDbUpdates = 0;
DB::listen(static function ($query) use (&$onlineDbUpdates) {
    if (preg_match('/^\s*update\s+["`]?v2_user\b/i', $query->sql)) $onlineDbUpdates++;
});
$start = now()->startOfSecond();
Carbon::setTestNow($start);
$one = ['alive' => [7 => ['192.0.2.7', '192.0.2.8']], 'online' => [7 => 3]];
$two = ['alive' => [8 => ['192.0.2.7']], 'online' => [8 => 1]];
reportNode($a, $one);
reportNode($a, $one);
verify($a->online === 1 && $a->online_conn === 3, 'multiple IPs and duplicate heartbeats count one user');
verify(DB::table('v2_user')->find(7)->online_count === 2, 'device tracking is preserved');
verify($onlineDbUpdates === 1 && Redis::ttl('device:db_throttle:cf:7') > 0,
    'CF repeated snapshots throttle SQL device projections');
reportNode($a, ['alive' => [7 => ['192.0.2.77']]]);
$cfDeviceFields = Redis::hkeys('user_devices:7');
verify(in_array('17:192.0.2.7', $cfDeviceFields, true)
    && in_array('17:192.0.2.77', $cfDeviceFields, true)
    && $onlineDbUpdates === 1,
    'CF isolate snapshots merge IPs without per-heartbeat SQL writes');
Carbon::setTestNow($start->copy()->addSeconds(120));
reportNode($a, $two);
reportNode($a, []);
reportNode($a, ['alive' => [], 'online' => []]);
verify($a->online === 2 && $a->online_conn === 4, 'partial snapshots merge by account; empty heartbeat does not clear them');
reportNode($b, $one);
verify($b->online === 1 && $b->online_conn === 3 && $a->online === 2, 'nodes remain independent');
reportNode($a, ['online' => [7 => 2, 9 => 40]]);
verify($a->online === 2 && $a->online_conn === 3, 'latest connection counts only for active users');
$rows = collect((new ManageController())->getNodes(Request::create('/'))->getData(true)['data'])->keyBy('id');
$plugin = (new XboardNodeManager())->status(17);
verify($rows[17]['online'] === 2 && $rows[17]['online_conn'] === 3 && $plugin['online'] === 2
    && $plugin['online_conn'] === 3, 'native and plugin management agree');
ServerService::processTraffic($a, [9 => [200, 300]]);
verify(Bus::dispatched(TrafficFetchJob::class)->count() === 1 && $a->online === 2
    && !Cache::has(CacheKey::get('SERVER_VLESS_ONLINE_USER', 17)), 'legacy traffic still bills but cannot set CF presence');
$beforeOrdinaryUpdates = $onlineDbUpdates;
reportNode($ordinary, ['alive' => [9 => ['198.51.100.9']]]);
reportNode($ordinary, ['alive' => [9 => ['198.51.100.9']]]);
verify($onlineDbUpdates === $beforeOrdinaryUpdates + 2 && !Redis::exists('device:db_throttle:cf:9'),
    'ordinary node retains the existing unthrottled device update path');
reportNode($ordinary, ['alive' => $one['alive'] + $two['alive'], 'metrics' => ['active_connections' => 12]]);
verify($ordinary->online === 2 && $ordinary->online_conn === 12, 'ordinary node keeps metrics');
reportNode($ordinary, $two);
verify($ordinary->online === 1, 'ordinary snapshot replaces the previous one');
reportNode($ordinary, ['alive' => []]);
verify($ordinary->online === 0, 'ordinary empty snapshot clears the count');
$a->enabled = false;
verify($a->online === 0 && $a->online_conn === 0, 'disabled node reports zero');
$a->enabled = true;
Cache::put(CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', 17), time() - 301, 3600);
verify($a->online === 0 && $a->online_conn === 0, 'offline node reports zero');
reportNode($a, []);
Carbon::setTestNow($start->copy()->addSeconds(301));
verify($a->online === 1 && $a->online_conn === 1, 'expiry is per user, even without a new report');
reportNode($a, $two);
verify(Redis::zcard('cf:presence:v1:17:users') === 1 && Redis::ttl('cf:presence:v1:17:users') > 0, 'prune expired users and expire the node key');
Carbon::setTestNow($start->copy()->addSeconds(602));
verify($a->online === 0 && $a->online_conn === 0 && $b->online === 0, 'no stale count after all heartbeats stop');
Carbon::setTestNow();
