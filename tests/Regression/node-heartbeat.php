<?php
// Isolated regression: verify every authenticated UniProxy activity refreshes
// last_check_at without touching production DB, Redis, nodes, or the network.
if (PHP_SAPI !== 'cli') exit(1);

use App\Http\Controllers\V1\Server\UniProxyController;
use App\Models\Server;
use App\Services\DeviceStateService;
use App\Support\Setting;
use App\Utils\CacheKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function ($app): void {
    $app['config']->set([
        'app.env' => 'testing',
        'app.key' => 'base64:' . base64_encode(str_repeat('h', 32)),
        'database.default' => 'sqlite',
        'database.connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']],
        'cache.default' => 'array',
        'cache.stores.array' => ['driver' => 'array'],
        'cache.stores.redis' => ['driver' => 'array'],
        'session.driver' => 'array',
        'logging.default' => 'null',
        'queue.default' => 'sync',
        'v2board' => [],
    ]);
});
$app->make(Kernel::class)->bootstrap();
Http::preventStrayRequests();

function check(bool $condition, string $name): void
{
    if (!$condition) throw new RuntimeException($name);
    echo "[OK] {$name}\n";
}

$controller = new UniProxyController(new DeviceStateService());
$node = (new Server())->forceFill([
    'id' => 17,
    'type' => Server::TYPE_HYSTERIA,
    'parent_id' => null,
    'group_ids' => [],
    'port' => 443,
    'server_port' => 443,
    'host' => 'node.example.invalid',
    'protocol_settings' => [
        'version' => 2,
        'hop_interval' => 30,
        'tls' => ['server_name' => 'node.example.invalid'],
        'bandwidth' => ['up' => 100, 'down' => 100],
        'obfs' => ['open' => false],
    ],
]);
$key = CacheKey::get('SERVER_HYSTERIA_LAST_CHECK_AT', 17);

$cases = [
    'config' => ['GET', '/api/v1/server/UniProxy/config', [], null],
    'user' => ['GET', '/api/v1/server/UniProxy/user', [], null],
    'push' => ['POST', '/api/v1/server/UniProxy/push', [], '[]'],
    'alive' => ['POST', '/api/v1/server/UniProxy/alive', [], '[]'],
    'status' => ['POST', '/api/v1/server/UniProxy/status', [
        'cpu' => 1,
        'mem' => ['total' => 1024, 'used' => 128],
        'swap' => ['total' => 0, 'used' => 0],
        'disk' => ['total' => 1024, 'used' => 128],
    ], null],
];

foreach ($cases as $name => [$method, $path, $params, $content]) {
    Cache::put($key, time() - 600, 3600);
    $server = ['CONTENT_TYPE' => 'application/json'];
    $body = $content ?? ($params ? json_encode($params, JSON_THROW_ON_ERROR) : null);
    $request = Request::create($path, $method, [], [], [], $server, $body);
    if ($params) $request->json()->replace($params);
    $request->attributes->set('node_info', $node);
    $app->instance('request', $request);

    $response = match ($name) {
        'config' => $controller->config($request),
        'user' => $controller->user($request),
        'push' => $controller->push($request),
        'alive' => $controller->alive($request),
        'status' => $controller->status($request),
    };

    check($response->getStatusCode() === 200, "{$name} endpoint remains successful");
    check((int) Cache::get($key) > time() - 600, "{$name} refreshes last_check_at");
}
