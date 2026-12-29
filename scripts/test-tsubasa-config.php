<?php

// Offline regression: real model casts, both node-config builders and the
// tsubasa subscription exporter, without booting the app or touching a DB.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Models\Server;
use App\Protocols\Tsubasa;
use App\Services\ServerService;
use App\Services\V2bX\NodeConfig;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;

$container = new Container();
Container::setInstance($container);
Facade::setFacadeApplication($container);
$container->instance('app', $container);
$container->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $container));
$checks = 0;
$expect = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};

$makeNode = static function (string $profile, array $settings = [], string $port = '15300'): Server {
    return (new Server())->forceFill([
        'type' => Server::TYPE_TSUBASA, 'backend_profile' => $profile, 'name' => 'Local Tsubasa',
        'host' => '127.0.0.1', 'port' => $port, 'server_port' => 15300, 'rate' => 1,
        'route_ids' => [],
        'protocol_settings' => array_replace([
            'transport' => 'udp', 'masquerade' => 'quic', 'sni' => 'www.example.test',
            'look_target' => '', 'fec' => true, 'fec_target' => 0.001,
        ], $settings),
    ]);
};

$expect(in_array(Server::TYPE_TSUBASA, Server::VALID_TYPES, true), 'tsubasa missing from VALID_TYPES');

// Model cast keeps the declared types, including the float FEC target.
$cast = $makeNode('legacy')->protocol_settings;
$expect($cast['transport'] === 'udp' && $cast['masquerade'] === 'quic', 'string casts changed');
$expect($cast['fec'] === true, 'fec must stay boolean true');
$expect(is_float($cast['fec_target']) && abs($cast['fec_target'] - 0.001) < 1e-12, 'fec_target must stay float 0.001');
$expect($makeNode('legacy', ['fec' => false])->protocol_settings['fec'] === false, 'fec=false not preserved');
$defaults = (new Server())->forceFill([
    'type' => Server::TYPE_TSUBASA, 'protocol_settings' => [],
])->protocol_settings;
$expect($defaults['transport'] === 'auto' && $defaults['masquerade'] === 'quic'
    && $defaults['sni'] === '' && $defaults['fec'] === true
    && abs($defaults['fec_target'] - 0.001) < 1e-12, 'tsubasa defaults changed');

foreach (['legacy', 'v2bx-extended'] as $profile) {
    $config = ServerService::buildNodeConfig($makeNode($profile));
    $expect($config['protocol'] === 'tsubasa', "$profile protocol mismatch");
    $expect($config['server_port'] === 15300 && $config['host'] === '127.0.0.1', "$profile endpoint mismatch");
    $expect($config['transport'] === 'udp' && $config['masquerade'] === 'quic', "$profile transport mismatch");
    $expect($config['sni'] === 'www.example.test' && $config['fec'] === true, "$profile sni/fec mismatch");
    $expect(abs($config['fec_target'] - 0.001) < 1e-12, "$profile fec_target mismatch");
}
$extended = NodeConfig::build($makeNode('v2bx-extended'));
$expect($extended['traffic_batch'] === true && $extended['v2bx_contract'] === 1, 'extended contract fields missing');
$expect($extended['sni'] === 'www.example.test', 'extended sni missing');

// Invalid settings must be rejected, never silently stored.
$rejects = [
    [['masquerade' => 'tls', 'transport' => 'udp'], 'tls look without faketcp'],
    [['masquerade' => 'quic', 'transport' => 'faketcp'], 'quic look with faketcp'],
    [['transport' => 'tcp'], 'unknown transport'],
    [['masquerade' => 'bogus'], 'unknown masquerade'],
    [['fec_target' => 1.0], 'fec_target at 1'],
    [['fec_target' => -0.1], 'negative fec_target'],
];
foreach ($rejects as [$settings, $label]) {
    foreach (['legacy', 'v2bx-extended'] as $profile) {
        try {
            ServerService::buildNodeConfig($makeNode($profile, $settings));
            throw new RuntimeException("accepted invalid case: $label ($profile)");
        } catch (ValidationException $e) {
            $expect(isset($e->errors()['protocol_settings']), "missing validation message: $label");
        }
    }
}
// TLS look with fake-TCP is valid; quic/tls may omit SNI for client auto-selection.
$tls = ServerService::buildNodeConfig($makeNode('legacy', ['transport' => 'faketcp', 'masquerade' => 'tls']));
$expect($tls['masquerade'] === 'tls' && $tls['transport'] === 'faketcp', 'tls+faketcp rejected');
ServerService::buildNodeConfig($makeNode('legacy', ['transport' => 'faketcp', 'masquerade' => 'tls', 'sni' => '']));
ServerService::buildNodeConfig($makeNode('legacy', ['masquerade' => 'quic', 'sni' => '']));
ServerService::buildNodeConfig($makeNode('legacy', ['masquerade' => 'obfs-tls', 'sni' => '']));
ServerService::buildNodeConfig($makeNode('legacy', ['masquerade' => 'none', 'sni' => '']));
try {
    ServerService::buildNodeConfig($makeNode('legacy', ['look_target' => 'not a host']));
    throw new RuntimeException('accepted invalid look_target');
} catch (ValidationException $e) {
    $expect(true, 'invalid look_target rejected');
}

// Subscription output: real protocol class, same fields the panel stored.
$cases = [
    [['transport' => 'udp', 'masquerade' => 'quic'], ['look' => 'quic', 'sni' => 'www.example.test', 'hello' => 'browser'], 'udp quic'],
    [['transport' => 'udp', 'masquerade' => 'quic', 'sni' => ''], ['look' => 'quic', 'hello' => 'browser'], 'quic auto site'],
    [['transport' => 'faketcp', 'masquerade' => 'tls'], ['look' => 'tls', 'sni' => 'www.example.test', 'transport' => 'faketcp', 'hello' => 'browser'], 'faketcp tls'],
    [['transport' => 'udp', 'masquerade' => 'obfs-tls', 'sni' => ''], ['obfs' => 'tls'], 'obfs-tls'],
    [['transport' => 'auto', 'masquerade' => 'none', 'sni' => ''], ['transport' => 'faketcp-auto'], 'auto none'],
    [['transport' => 'auto', 'masquerade' => 'quic'], ['transport' => 'faketcp-auto', 'look' => 'quic', 'sni' => 'www.example.test', 'hello' => 'browser'], 'auto quic'],
];
foreach ($cases as [$settings, $expectedQuery, $label]) {
    $node = $makeNode('legacy', $settings);
    $item = $node->toArray();
    $item['password'] = '11111111-2222-3333-4444-555555555555';
    $list = Tsubasa::buildList([$item]);
    $uri = trim($list);
    $parts = parse_url($uri);
    $expect(($parts['scheme'] ?? '') === 'tsubasa', "$label scheme");
    $expect(($parts['user'] ?? '') === $item['password'], "$label password");
    $expect(($parts['host'] ?? '') === '127.0.0.1' && ($parts['port'] ?? 0) === 15300, "$label host/port");
    parse_str($parts['query'] ?? '', $query);
    ksort($expectedQuery);
    ksort($query);
    $expect($query === $expectedQuery, "$label query mismatch: " . json_encode($query));
    $expect(urldecode($parts['fragment'] ?? '') === 'Local Tsubasa', "$label name");
    // yamabiko accepts base64-wrapped lists; prove the body survives wrapping.
    $expect(base64_decode(base64_encode($list)) === $list, "$label base64 round trip");
}
$foreign = $makeNode('legacy')->toArray();
$foreign['type'] = 'vless';
$foreign['password'] = 'secret';
$expect(Tsubasa::buildList([$foreign]) === '', 'non-tsubasa nodes must not leak into tsubasa output');

// Same subscription URL stays clean for other clients: only Tsubasa lists the type.
$expect((new ReflectionClass(Tsubasa::class))->newInstanceWithoutConstructor()->flags === ['yamabiko', 'tsubasa'], 'yamabiko flag missing');
foreach (glob(dirname(__DIR__) . '/app/Protocols/*.php') as $file) {
    $class = 'App\\Protocols\\' . basename($file, '.php');
    if (!class_exists($class) || $class === Tsubasa::class || !is_subclass_of($class, \App\Support\AbstractProtocol::class)) {
        continue;
    }
    $props = (new ReflectionClass($class))->getDefaultProperties();
    $expect(!in_array(Server::TYPE_TSUBASA, $props['allowedProtocols'] ?? [], true), "$class would leak tsubasa nodes");
}
echo "tsubasa API/subscription regression passed ($checks checks).\n";
