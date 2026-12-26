<?php

// CLI regression: isolated SQLite, array cache, fake queue and fake WeCom.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Models\Server;
use App\Services\Plugin\PluginConfigService;
use App\Utils\CacheKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Bus, Cache, Crypt, DB, Http, Schema};
use Plugin\WecomNodeStatus\Jobs\SendNodeStatus;
use Plugin\WecomNodeStatus\{NodeMonitor, Plugin};

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function ($app) {
    $app['config']->set([
        'app.env' => 'testing', 'app.key' => 'base64:' . base64_encode(str_repeat('x', 32)),
        'database.default' => 'node_test',
        'database.connections.node_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'cache.default' => 'array', 'cache.stores.redis' => ['driver' => 'array'],
        'session.driver' => 'array', 'logging.default' => 'null', 'queue.default' => 'sync',
    ]);
});
$app->make(Kernel::class)->bootstrap();
function check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}
check(DB::connection()->getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
    && Cache::getStore() instanceof Illuminate\Cache\ArrayStore, 'Refuse persistent stores');
Bus::fake();
Http::preventStrayRequests();
$messages = [];
$reply = 'ok';
Http::fake(static function ($request) use (&$messages, &$reply) {
    $messages[] = $request->data();
    if ($reply === 'timeout') {
        throw new RuntimeException('Simulated timeout');
    }
    return Http::response(['errcode' => $reply === 'ok' ? 0 : 40001]);
});
Schema::create('v2_plugins', static function ($t) {
    $t->string('code'); $t->boolean('is_enabled'); $t->text('config'); $t->timestamp('updated_at')->nullable();
});
Schema::create('v2_server', static function ($t) {
    $t->integer('id')->primary(); $t->string('type'); $t->integer('parent_id')->nullable();
    $t->boolean('show'); $t->boolean('enabled')->nullable();
});
$url = 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=' . '00000000-0000-0000-0000-000000000000';
DB::table('v2_plugins')->insert(['code' => NodeMonitor::CODE, 'is_enabled' => true,
    'config' => json_encode(['webhook_secret' => Crypt::encryptString($url)])]);
function addNode(int $id, bool $show = true, ?bool $enabled = null, ?int $parent = null): void
{
    DB::table('v2_server')->insert(['id' => $id, 'type' => 'vless', 'show' => $show,
        'enabled' => $enabled, 'parent_id' => $parent]);
}
function heartbeat(int $id, ?int $stamp): void
{
    $key = CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', $id);
    $stamp === null ? Cache::forget($key) : Cache::forever($key, $stamp);
}
function scanAt(int $seconds): void
{
    global $base, $monitor;
    Carbon::setTestNow(Carbon::createFromTimestamp($base + $seconds));
    $monitor->scan();
}
function jobs(): array
{
    return Bus::dispatched(SendNodeStatus::class)->values()->all();
}
function snapshot(): array
{
    return Cache::get(NodeMonitor::STATE)['nodes'];
}
$monitor = new NodeMonitor();
$plugin = new Plugin(NodeMonitor::CODE);
$base = time();
addNode(223); addNode(224, false); addNode(225, true, false);
heartbeat(223, $base);
check(Server::find(223)->available_status === Server::STATUS_ONLINE_NO_PUSH, 'Fixture: heartbeat without push');
scanAt(0);
check(array_keys(snapshot()) === [223] && !jobs() && !$messages, 'Silent initial online; show and enabled filters');
heartbeat(223, null);
scanAt(10); scanAt(69);
check(!jobs(), 'No offline at 59 seconds');
heartbeat(223, $base + 69); scanAt(70);
heartbeat(223, null); scanAt(80); scanAt(139);
check(!jobs(), 'Flapping must reset timer');
$lock = Cache::lock(NodeMonitor::STATE . ':lock', 30);
check($lock->get(), 'Lock fixture');
scanAt(140); check(!jobs(), 'Parallel scan must not run'); $lock->release();
scanAt(140); scanAt(140);
check(count(jobs()) === 1 && !$messages, 'One queued event after 60 seconds, no HTTP in scheduler');
$down = jobs()[0];
check($down->connection === 'redis' && $down->queue === 'send_telegram' && !str_contains(serialize($down), $url), 'Queue metadata');
$down->handle($monitor); $down->handle($monitor); scanAt(240);
check($messages === [['msgtype' => 'text', 'text' => ['content' => '服务掉线：223']]] && count(jobs()) === 1, 'Offline once');
heartbeat(223, $base + 250); scanAt(250); scanAt(309);
check(count(jobs()) === 1, 'No recovery at 59 seconds');
heartbeat(223, null); scanAt(310); heartbeat(223, $base + 320); scanAt(320); scanAt(379);
check(count(jobs()) === 1, 'Recovery fluctuation resets timer');
scanAt(380); jobs()[1]->handle($monitor); jobs()[1]->handle($monitor); scanAt(450);
check(count($messages) === 2 && $messages[1] === ['msgtype' => 'text', 'text' => ['content' => '服务恢复：223']], 'Recovery once');
addNode(226, true, true, 223); scanAt(460);
check(snapshot()[226]['online'] && !isset(snapshot()[226]['since']), 'Child inherits heartbeat');
heartbeat(223, null); scanAt(470); scanAt(530);
check(count(jobs()) === 4, 'Parent and child independently queued');
$reply = 'timeout'; jobs()[2]->handle($monitor); jobs()[2]->handle($monitor);
$reply = 'rejected'; jobs()[3]->handle($monitor); jobs()[3]->handle($monitor); scanAt(650);
check(count($messages) === 4 && $messages[3]['text']['content'] === '服务掉线：226' && count(jobs()) === 4, 'Child ID, no repeated timeout or rejection');
DB::table('v2_server')->where('id', 223)->update(['show' => 0]);
DB::table('v2_server')->where('id', 226)->delete(); scanAt(660);
check(snapshot() === [], 'Disable/delete clears state');
DB::table('v2_server')->where('id', 223)->update(['show' => 1]);
scanAt(670); scanAt(729); check(count(jobs()) === 4, 'Newly enabled offline still waits');
scanAt(730); DB::table('v2_server')->where('id', 223)->update(['show' => 0]);
jobs()[4]->handle($monitor); check(count($messages) === 4, 'Disabled before delivery');
addNode(227); scanAt(740); scanAt(800); scanAt(860);
check(count(jobs()) === 7 && jobs()[5]->event === jobs()[6]->event, 'Requeue unclaimed event with same token');
$reply = 'ok'; jobs()[6]->handle($monitor); jobs()[5]->handle($monitor);
check(count($messages) === 5, 'Claim only once after queue delay');
heartbeat(227, $base + 870); scanAt(870); scanAt(930);
DB::table('v2_plugins')->update(['is_enabled' => false]); jobs()[7]->handle($monitor);
$plugin->cleanup(); scanAt(1000);
check(!Cache::has(NodeMonitor::STATE) && count($messages) === 5, 'Plugin disabled: no delivery and no state');
DB::table('v2_plugins')->update(['is_enabled' => true]);
DB::table('v2_server')->delete();
for ($id = 1; $id <= 20; ++$id) { addNode($id); }
scanAt(1100); scanAt(1160);
foreach (array_slice(jobs(), 8) as $job) { $job->handle($monitor); }
check(count($messages) === 23, 'Throttle a burst without losing unclaimed events');
scanAt(1220);
foreach (array_slice(jobs(), 28) as $job) { $job->handle($monitor); }
check(count($messages) === 25, 'Deliver remaining two events on next scan');

// Exercise the same plugin config service used by the admin settings form.
$configService = app(PluginConfigService::class);
$fields = $configService->getConfig(NodeMonitor::CODE);
check($fields['offline_hold_minutes']['type'] === 'number' && $fields['offline_hold_minutes']['value'] === 1
    && $fields['recovery_hold_minutes']['type'] === 'number' && $fields['recovery_hold_minutes']['value'] === 1,
    'Admin form exposes independent 1-minute numeric defaults');
$encryptedWebhook = DB::table('v2_plugins')->where('code', NodeMonitor::CODE)->value('config');
$configService->updateConfig(NodeMonitor::CODE, [
    'webhook_secret' => '', 'offline_hold_minutes' => 2, 'recovery_hold_minutes' => 3,
]);
$storedConfig = json_decode(DB::table('v2_plugins')->where('code', NodeMonitor::CODE)->value('config'), true);
$fields = $configService->getConfig(NodeMonitor::CODE);
check($storedConfig['webhook_secret'] === json_decode($encryptedWebhook, true)['webhook_secret']
    && $fields['offline_hold_minutes']['value'] === 2 && $fields['recovery_hold_minutes']['value'] === 3,
    'Admin config persists both thresholds and retains write-only webhook');
try {
    $configService->updateConfig(NodeMonitor::CODE, [
        'webhook_secret' => '', 'offline_hold_minutes' => 31, 'recovery_hold_minutes' => 3,
    ]);
    check(false, 'Admin config rejects a threshold above 30 minutes');
} catch (InvalidArgumentException) {
    check(true, 'Admin config rejects a threshold above 30 minutes');
}
addNode(228);
scanAt(1300); scanAt(1419);
check(count(jobs()) === 30, 'Configured 2-minute offline confirmation waits 119 seconds');
scanAt(1420);
check(count(jobs()) === 31, 'Configured offline event queues at 120 seconds');
jobs()[30]->handle($monitor);
check($messages[25]['text']['content'] === '服务掉线：228', 'Configured offline event message');
heartbeat(228, $base + 1430); scanAt(1430); scanAt(1609);
check(count(jobs()) === 31, 'Configured 3-minute recovery confirmation waits 179 seconds');
scanAt(1610);
check(count(jobs()) === 32, 'Configured recovery event queues at 180 seconds');
jobs()[31]->handle($monitor);
check($messages[26]['text']['content'] === '服务恢复：228', 'Configured recovery event message');
echo "PASS: isolated WeCom node status regression; configurable 2m/3m down/up thresholds, default 1m, range validation, flapping, filters, child IDs, locks, queue replay, failures, cleanup and burst control\n";
