<?php
// Local regression only: no real CF calls, persistent database, or Redis queue.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Models\Server;
use App\Protocols\{ClashMeta, Shadowrocket};
use App\Services\Plugin\PluginManager;
use App\Services\V2bX\NodeConfig;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Bus, Cache, DB, Http, Route, Schema};
use Plugin\CfNodeManager\Jobs\DeployCfNodeJob;
use Plugin\CfNodeManager\Models\CfDomain;
use Plugin\CfNodeManager\Services\{NodeManager, PluginSettings, WorkerDeployer};

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function ($app) {
    $app['config']->set([
        'app.env' => 'testing', 'app.key' => 'base64:' . base64_encode(str_repeat('x', 32)),
        'database.default' => 'cf_test',
        'database.connections' => ['cf_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']],
        'cache.default' => 'array', 'cache.stores.redis' => ['driver' => 'array'],
        'session.driver' => 'array', 'logging.default' => 'null', 'queue.default' => 'sync',
        'v2board.server_token' => 'test-only-server-token', 'v2board.secure_path' => 'test-admin',
    ]);
});
$app->make(Kernel::class)->bootstrap();
function check(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
    echo "[OK] $message\n";
}
function rejects(callable $operation, string $text): bool
{
    try { $operation(); } catch (Throwable $e) { return str_contains($e->getMessage(), $text); }
    return false;
}
function postData(array $data): Request { return Request::create('/', 'POST', $data); }
function previousOutputs(): string
{
    $hy = new Server(['name' => 'HY2', 'host' => 'entry.test', 'port' => '443-8000', 'server_port' => 443,
        'type' => 'hysteria', 'rate' => 1, 'protocol_settings' => ['version' => 2, 'hop_interval' => 15,
            'tls' => ['server_name' => 'cert.test'], 'masquerade' => ['type' => 'proxy', 'proxy' => ['url' => 'https://site.test']]]]);
    $config = NodeConfig::build($hy);
    $uri = Shadowrocket::buildHysteria('dummy', ['host' => $hy->host, 'name' => 'HY2', 'port' => 443,
        'ports' => $config['ports'], 'protocol_settings' => $hy->protocol_settings]);
    $reality = ClashMeta::buildVless('dummy', ['host' => 'entry.test', 'name' => 'Reality', 'port' => 443,
        'protocol_settings' => ['tls' => 2, 'network' => 'tcp', 'reality_settings' => ['server_name' => 'cert.test']]]);
    check($config['server_name'] === 'cert.test' && $config['ports'] === '443-8000' && $config['hop_interval'] === 15
        && str_contains($uri, 'sni=cert.test') && str_contains($uri, 'peer=cert.test') && str_contains($uri, 'mport=443-8000')
        && $reality['client-fingerprint'] === 'chrome' && $reality['reality-opts']['support-x25519mlkem768'], 'HY2, Shadowrocket, V2bX and REALITY');
    return json_encode([$config, $uri, $reality], JSON_THROW_ON_ERROR);
}
check(DB::connection()->getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:'
    && Cache::getStore() instanceof Illuminate\Cache\ArrayStore, 'isolated stores');
Bus::fake();
Http::preventStrayRequests();
$requests = [];
$failDelete = $failUpload = $hideDuringUpload = false;
Http::fake(static function ($request) use (&$requests, &$failDelete, &$failUpload, &$hideDuringUpload) {
    $path = parse_url($request->url(), PHP_URL_PATH);
    $method = $request->method();
    $requests[] = [$method, $path];
    $upload = $method === 'PUT' && preg_match('~/workers/scripts/[^/]+$~', $path);
    if ($upload && $hideDuringUpload) {
        $serverId = CfDomain::firstOrFail()->xboard_server_id;
        (new ManageController())->update(postData(['id' => $serverId, 'show' => 0]));
    }
    if (($failDelete && $method === 'DELETE') || ($failUpload && $upload)) {
        return Http::response(['success' => false, 'errors' => [['message' => 'test failure']]], 503);
    }
    $result = match (true) {
        str_ends_with($path, '/tokens/verify') => ['status' => 'active'],
        str_ends_with($path, '/accounts') => [['id' => 'acct']],
        str_ends_with($path, '/zones') => [['id' => 'zone', 'name' => 'example.test', 'status' => 'active', 'account' => ['id' => 'acct']]],
        str_ends_with($path, '/workers/subdomain') => ['subdomain' => 'test'],
        str_contains($path, '/storage/kv/namespaces') => ['id' => 'namespace'],
        str_ends_with($path, '/schedules') => [['cron' => '*/3 * * * *']],
        str_ends_with($path, '/workers/domains') && $method === 'PUT' => ['id' => 'domain'],
        default => [],
    };
    return Http::response(['success' => true, 'result' => $result]);
});
Schema::create('v2_plugins', static function ($t) {
    $t->id(); $t->string('code')->unique(); $t->string('name'); $t->string('type'); $t->string('version');
    $t->text('config'); $t->boolean('is_enabled'); $t->timestamp('installed_at'); $t->timestamps();
});
Schema::create('v2_server', static function ($t) {
    $t->id(); $t->timestamps();
    foreach (['type', 'code', 'group_ids', 'route_ids', 'name', 'tags', 'host', 'port', 'protocol_settings'] as $k) { $t->text($k)->nullable(); }
    foreach (['parent_id', 'machine_id', 'rate', 'transfer_enable', 'u', 'd', 'server_port', 'sort', 'enabled', 'show'] as $k) { $t->integer($k)->nullable(); }
});
Schema::create('v2_server_group', static function ($t) { $t->id(); $t->string('name'); });
DB::table('v2_server_group')->insert([['id' => 1, 'name' => 'A'], ['id' => 2, 'name' => 'B']]);
$native = new ManageController();
$ordinary = DB::table('v2_server')->insertGetId(['name' => 'original', 'type' => 'vless', 'host' => 'original.test', 'show' => 1, 'enabled' => 1]);
$native->update(postData(['id' => $ordinary, 'show' => 0]));
check(!Server::find($ordinary)->show && Server::find($ordinary)->enabled, 'ordinary node without plugin tables');
$original = previousOutputs();
$plugins = app(PluginManager::class);
$code = 'cf_node_manager';
check($plugins->install($code) && $plugins->enable($code), 'install, migrate and enable');
$routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), '/plugin/cf_node_manager/'));
check($routes->count() === 11 && $routes->every(fn ($r) => in_array('admin', $r->gatherMiddleware(), true)
    && method_exists($r->getControllerClass(), $r->getActionMethod())), '11 admin-protected routes');
check(Route::has('cf_node_manager.page') && str_contains(view('admin', ['secure_path' => 'test-admin', 'title' => 'test',
    'version' => '1', 'logo' => ''])->render(), 'cf-node-manager') && view()->exists('CfNodeManager::admin.manager'), 'admin menu bridge and standalone view');
$manager = new NodeManager();
check(rejects(fn () => $manager->create([]), '通信设置') && !$requests, 'placeholder blocked before any CF calls');
$settings = PluginSettings::update(['xb_base' => 'https://panel.test']);
check($settings['xb_traffic_flush_interval'] == 600 && $settings['xb_status_interval'] == 120 && $settings['worker_cron'] === '*/3 * * * *', 'unchanged reporting defaults');
$input = ['cf_token' => str_repeat('t', 30), 'account_name' => 'fixture', 'node_name' => 'Test CF',
    'zone_name' => 'example.test', 'hostname' => 'cf.example.test', 'group_ids' => '1,2'];
$domain = $manager->create($input);
$id = $domain->id;
$job = Bus::dispatched(DeployCfNodeJob::class)->first();
check($job && $job->connection === 'cf_deploy' && $job->queue === 'cf_deploy'
    && config('queue.connections.cf_deploy.retry_after') > $job->timeout, 'dedicated deployment queue');
check(rejects(fn () => $plugins->uninstall($code), '仍有 CF') && DB::table('v2_plugins')->value('is_enabled'), 'uninstall blocked before disable');
$plugins->disable($code);
$count = count($requests);
$job->handle();
check(count($requests) === $count && !$domain->fresh()->xboard_server_id, 'disabled plugin skips queued deploy');
$plugins->enable($code);
$lock = Cache::lock('cf_node_deploy:' . $id, 600);
$lock->get();
check(rejects(fn () => $manager->delete($id), '正在部署') && rejects(fn () => $job->handle(), '正在部署')
    && rejects(fn () => $manager->update($id, []), '正在部署') && count($requests) === $count, 'one shared exclusive lock');
$lock->release();
$failUpload = true;
$job->handle();
$domain->refresh();
check($domain->deploy_status === 'failed' && !$domain->xboard_server_id && !$domain->kv_namespace_id && Server::count() === 1, 'failed first deployment rolled back');
$failUpload = false;
$job->handle();
$domain->refresh();
$sid = $domain->xboard_server_id;
check($domain->deploy_status === 'active' && $sid && Server::find($sid)->show, 'mocked deployment and retry: ' . $domain->deploy_step . ' ' . $domain->last_error);
$cf = Server::find($sid);
$meta = ClashMeta::buildVless('dummy', $cf);
$shadow = Shadowrocket::buildVless('dummy', $cf);
check($meta['tls'] && $meta['network'] === 'ws' && $meta['ws-opts']['headers']['Host'] === $cf->host
    && $meta['servername'] === $cf->host && str_contains($shadow, 'sni=' . $cf->host) && str_contains($shadow, 'type=ws'), 'ClashMeta and Shadowrocket WS/TLS');
$rows = collect($native->getNodes(postData([]))->getData(true)['data'])->keyBy('id');
check(!empty($rows[$sid]['cf_managed']) && empty($rows[$ordinary]['cf_managed']), 'only linked nodes use the address-only editor');
$count = count($requests);
$editHost = fn ($host) => $native->update(postData(['id' => $sid, 'cf_connection_host' => $host]));
check($editHost('https://edge.example.test:443/')->status() === 422 && $editHost('123.321.45.6')->status() === 422
    && Server::find($sid)->host === $domain->hostname, 'URLs and invalid IPs cannot replace the dial address');
check($editHost('203.0.113.8')->status() === 200 && Server::find($sid)->host === '203.0.113.8'
    && $editHost('2001:db8::1')->status() === 200 && Server::find($sid)->host === '2001:db8::1'
    && $editHost($domain->hostname)->status() === 200 && Server::find($sid)->host === $domain->hostname,
    'IPv4, IPv6 and restore original service domain');
$payload = ['id' => $sid, 'name' => 'Do not overwrite', 'type' => 'vless', 'host' => 'edge.example.test',
    'code' => 'wrong', 'port' => '8443', 'server_port' => 8443, 'rate' => 5, 'group_ids' => [],
    'protocol_settings' => ['tls' => 1, 'tls_settings' => ['server_name' => 'wrong.test'],
        'network' => 'ws', 'network_settings' => ['path' => '/wrong', 'headers' => ['Host' => 'wrong.test']]]];
$form = \App\Http\Requests\Admin\ServerSave::create('/', 'POST', $payload);
$form->setContainer(app())->setRedirector(app('redirect'));
$form->validateResolved();
check($native->save($form)->status() === 200 && count($requests) === $count, 'legacy edit does not contact Cloudflare');
$edited = Server::find($sid);
$meta = ClashMeta::buildVless('dummy', $edited);
$uri = Shadowrocket::buildVless('dummy', $edited);
parse_str(parse_url(trim($uri), PHP_URL_QUERY), $params);
check($edited->host === 'edge.example.test' && $edited->name === $cf->name && $edited->code === $cf->code
    && $edited->group_ids === $cf->group_ids && $edited->protocol_settings === $cf->protocol_settings
    && $edited->port === $cf->port && $domain->fresh()->hostname === 'cf.example.test'
    && $meta['server'] === $edited->host && $meta['servername'] === $domain->hostname
    && $meta['ws-opts']['headers']['Host'] === $domain->hostname && parse_url(trim($uri), PHP_URL_HOST) === $edited->host
    && $params['sni'] === $domain->hostname && $params['host'] === $domain->hostname && $params['path'] === '/',
    'only CDN dial address changes; both subscription outputs preserve Worker SNI and WS settings');
check($editHost('cdn.example.test')->status() === 200, 'new editor updates an already overridden address');
$native->update(postData(['id' => $sid, 'show' => 0]));
$manager->update($id, ['node_name' => 'Renamed']);
check(!$domain->fresh()->enabled && !Server::find($sid)->show && !Server::find($sid)->enabled, 'native switch survives plugin edit');
$manager->toggle($id, true);
check(Server::find($sid)->enabled && Server::find($sid)->show, 'plugin switch reflected in native list');
$hideDuringUpload = true;
$job->handle();
$hideDuringUpload = false;
check(!$domain->fresh()->enabled && !Server::find($sid)->show && $domain->fresh()->deploy_status === 'active', 'newest switch wins during redeploy');
check(Server::find($sid)->host === 'cdn.example.test' && Server::find($sid)->protocol_settings === $cf->protocol_settings,
    'CDN address survives plugin rename, toggle and redeployment');
$ids = [$ordinary, $sid];
$native->batchUpdate(postData(['ids' => $ids, 'show' => 1]));
$native->batchUpdate(postData(['ids' => $ids, 'show' => 0]));
check(!$domain->fresh()->enabled && !Server::find($sid)->enabled && !Server::find($ordinary)->show && Server::find($ordinary)->enabled, 'mixed batch switches preserve ordinary semantics');
check($native->batchDelete(postData(['ids' => $ids]))->status() === 409 && $native->drop(postData(['id' => $sid]))->status() === 409
    && $native->copy(postData(['id' => $sid]))->status() === 409 && Server::count() === 2, 'mixed delete, single delete and copy protected');
$domain->update(['xboard_server_id' => $ordinary]);
check(rejects(fn () => $manager->delete($id), '关联不匹配') && rejects(fn () => $manager->toggle($id, true), '关联不匹配')
    && !Server::find($ordinary)->show && !$domain->fresh()->enabled, 'wrong ownership is never written or deleted');
$domain->update(['xboard_server_id' => $sid]);
$failDelete = true;
check(rejects(fn () => $manager->delete($id), '删除未完成') && Server::find($sid) && $domain->fresh()->deploy_step === 'delete_failed', 'remote cleanup failure retains association');
$failDelete = false;
$manager->delete($id);
check(!Server::find($sid) && Server::find($ordinary) && !CfDomain::count(), 'retry cleanup affects only managed node');
check($plugins->uninstall($code) && !Schema::hasTable('cf_domains') && !Schema::hasTable('cf_deploy_logs') && !Schema::hasTable('cf_accounts'), 'isolated rollback');
check($original === previousOutputs(), 'existing protocol snapshots identical');
