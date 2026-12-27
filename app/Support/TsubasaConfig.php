<?php

namespace App\Support;

use App\Models\Server;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for tsubasa node settings: validated once here and
 * consumed by both the legacy and V2bX-extended node config builders.
 */
class TsubasaConfig
{
    public const TRANSPORTS = ['udp', 'faketcp', 'auto'];
    public const MASQUERADES = ['quic', 'tls', 'obfs-tls', 'none'];

    public static function build(Server $node): array
    {
        $p = $node->protocol_settings ?? [];
        $transport = (string) ($p['transport'] ?? 'udp');
        $masquerade = (string) ($p['masquerade'] ?? 'quic');
        $sni = trim((string) ($p['sni'] ?? ''));
        $lookTarget = trim((string) ($p['look_target'] ?? ''));
        $fec = (bool) ($p['fec'] ?? true);
        $fecTarget = array_key_exists('fec_target', $p) ? (float) $p['fec_target'] : 0.001;

        if (!in_array($transport, self::TRANSPORTS, true)) {
            self::fail('tsubasa 传输方式只支持 udp、faketcp 或 auto');
        }
        if (!in_array($masquerade, self::MASQUERADES, true)) {
            self::fail('tsubasa 伪装模式只支持 quic、tls、obfs-tls 或 none');
        }
        if ($masquerade === 'tls' && $transport !== 'faketcp') {
            self::fail('tsubasa 的 tls 伪装必须使用 faketcp 传输');
        }
        if ($masquerade === 'quic' && $transport === 'faketcp') {
            self::fail('tsubasa 的 quic 伪装不能搭配 faketcp，请改用 tls 伪装或 udp/auto 传输');
        }
        if (in_array($masquerade, ['quic', 'tls'], true) && $sni === '') {
            self::fail('tsubasa 的 ' . $masquerade . ' 伪装需要填写 SNI 域名');
        }
        if ($lookTarget !== '' && !preg_match('/^[^\s:]+:\d{1,5}$/', $lookTarget)) {
            self::fail('tsubasa 的转发站点须为 host:port');
        }
        if (!is_finite($fecTarget) || $fecTarget < 0 || $fecTarget >= 1) {
            self::fail('tsubasa 的 FEC 残余丢包目标须在 [0, 1) 之间');
        }
        $port = (int) $node->server_port;
        if ($port < 1 || $port > 65535) {
            self::fail('tsubasa 后端端口必须是 1–65535 内的单个固定端口');
        }

        return [
            'transport' => $transport,
            'masquerade' => $masquerade,
            'sni' => $sni,
            'look_target' => $lookTarget,
            'fec' => $fec,
            'fec_target' => $fecTarget,
        ];
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['protocol_settings' => $message]);
    }
}
