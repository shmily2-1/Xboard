<?php

namespace App\Support;

use App\Models\Server;
use InvalidArgumentException;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for tsubasa node settings: validated once here and
 * consumed by both the legacy and V2bX-extended node config builders.
 */
class TsubasaConfig
{
    public const TRANSPORTS = ['udp', 'faketcp', 'auto'];
    public const MASQUERADES = ['quic', 'tls', 'obfs-tls', 'none'];
    public const MAX_PORTS = 64;

    /**
     * Parse the node subscription port as a single port or a contiguous range.
     * Returns null for a single port and FIRST-LAST for a range.
     */
    public static function ports(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('tsubasa 订阅端口必须是 1–65535 内的单端口或连续范围');
        }
        $text = trim((string) $value);
        if (!preg_match('/^([0-9]{1,5})(?:-([0-9]{1,5}))?$/D', $text, $matches)) {
            throw new InvalidArgumentException('tsubasa 订阅端口只支持单端口或连续范围（例如 20000-20063），不支持逗号列表');
        }
        $first = (int) $matches[1];
        $last = isset($matches[2]) ? (int) $matches[2] : $first;
        if ($first < 1 || $last > 65535 || $first > $last) {
            throw new InvalidArgumentException('tsubasa 端口范围必须在 1–65535 内且起始端口不大于结束端口');
        }
        if ($last - $first + 1 > self::MAX_PORTS) {
            throw new InvalidArgumentException('tsubasa 端口范围最多支持 ' . self::MAX_PORTS . ' 个连续端口');
        }
        return $first === $last ? null : "{$first}-{$last}";
    }

    public static function listenerPort(mixed $value): int
    {
        if (!is_int($value) && !is_string($value)) {
            throw new InvalidArgumentException('tsubasa 后端端口必须是 1–65535 内的单个端口');
        }
        $text = trim((string) $value);
        if (!preg_match('/^[0-9]{1,5}$/D', $text)) {
            throw new InvalidArgumentException('tsubasa 后端端口必须是 1–65535 内的单个端口');
        }
        $port = (int) $text;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('tsubasa 后端端口必须是 1–65535 内的单个端口');
        }
        return $port;
    }

    public static function firstPort(string $range): int
    {
        return (int) explode('-', $range, 2)[0];
    }

    public static function build(Server $node): array
    {
        $p = $node->protocol_settings ?? [];
        $transport = (string) ($p['transport'] ?? 'auto');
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
        if ($lookTarget !== '' && !preg_match('/^[^\s:]+:\d{1,5}$/', $lookTarget)) {
            self::fail('tsubasa 的转发站点须为 host:port');
        }
        if (!is_finite($fecTarget) || $fecTarget < 0 || $fecTarget >= 1) {
            self::fail('tsubasa 的 FEC 残余丢包目标须在 [0, 1) 之间');
        }
        try {
            $listener = self::listenerPort($node->server_port);
            $ports = self::ports($node->port ?? $listener);
        } catch (InvalidArgumentException $e) {
            self::fail($e->getMessage());
        }
        if ($ports !== null && self::firstPort($ports) !== $listener) {
            self::fail('tsubasa 端口范围的首端口必须与后端端口一致');
        }

        return [
            'transport' => $transport,
            'masquerade' => $masquerade,
            'ports' => $ports,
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
