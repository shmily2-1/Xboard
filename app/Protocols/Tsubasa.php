<?php

namespace App\Protocols;

use App\Models\Server;
use App\Support\AbstractProtocol;
use App\Utils\Helper;

/**
 * Subscription output for yamabiko (User-Agent "yamabiko") and other clients
 * that speak the tsubasa:// scheme. Other protocol handlers never list
 * TYPE_TSUBASA in their allowedProtocols, so the same subscription URL stays
 * clean for Shadowrocket/Clash users.
 */
class Tsubasa extends AbstractProtocol
{
    public $flags = ['yamabiko', 'tsubasa'];

    public $allowedProtocols = [
        Server::TYPE_TSUBASA,
    ];

    public function handle()
    {
        $user = $this->user;
        $uri = self::buildList($this->servers);
        return response(base64_encode($uri))
            ->header('content-type', 'text/plain')
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}");
    }

    public static function buildList(array $servers): string
    {
        $uri = '';
        foreach ($servers as $item) {
            if (($item['type'] ?? '') !== Server::TYPE_TSUBASA) {
                continue;
            }
            $uri .= self::buildTsubasa($item['password'], $item);
        }
        return $uri;
    }

    public static function buildTsubasa($password, $server)
    {
        $p = $server['protocol_settings'] ?? [];
        $name = rawurlencode($server['name']);
        $addr = Helper::wrapIPv6($server['host']);
        // getAvailableServers() randomizes `port` for a range. Tsubasa
        // learns the full pool from the server handshake, so always use the
        // stable listener port as the entry point (older nodes may only bind it).
        $portValue = trim((string) ($server['server_port'] ?? $server['port'] ?? ''));
        $port = (int) explode('-', $portValue, 2)[0];
        $query = [];
        $transport = (string) ($p['transport'] ?? 'auto');
        // tsubasa 313.05 share links spell the server-side "auto" as
        // "faketcp-auto". The server accepts auto, while subscribe.ParseURI
        // only accepts faketcp-auto on the client side.
        $clientTransport = $transport === 'auto' ? 'faketcp-auto' : $transport;
        if ($clientTransport !== '' && $clientTransport !== 'udp') {
            $query['transport'] = $clientTransport;
        }
        $masquerade = (string) ($p['masquerade'] ?? 'quic');
        $sni = trim((string) ($p['sni'] ?? ''));
        if ($masquerade === 'quic' || $masquerade === 'tls') {
            $query['look'] = $masquerade;
            if ($sni !== '') {
                $query['sni'] = $sni;
            }
            // V2bX tsubasa 313.05 servers understand the browser-shaped
            // one-round-trip hello. yamabiko 313.05 also self-learns this
            // capability from the server handshake if this hint is absent.
            $query['hello'] = 'browser';
        } elseif ($masquerade === 'obfs-tls') {
            $query['obfs'] = 'tls';
        }
        $qs = $query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '';
        return 'tsubasa://' . rawurlencode((string) $password) . "@{$addr}:{$port}{$qs}#{$name}\r\n";
    }
}
