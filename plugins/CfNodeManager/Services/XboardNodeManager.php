<?php

namespace Plugin\CfNodeManager\Services;

use Illuminate\Support\Facades\DB;
use Plugin\CfNodeManager\Models\CfDomain;

class XboardNodeManager
{
    /**
     * 与当前生产 VLESS/WS/TLS 节点一致的 protocol_settings 结构。
     */
    public static function protocolSettings(string $hostname): array
    {
        return [
            'tls' => 1,
            'tls_settings' => [
                'server_name' => $hostname,
                'allow_insecure' => false,
                'ech' => null,
            ],
            'flow' => null,
            'encryption' => [
                'enabled' => false,
                'encryption' => null,
                'decryption' => null,
            ],
            'network' => 'ws',
            'network_settings' => [
                'path' => '/',
                'headers' => [
                    'Host' => $hostname,
                ],
            ],
            'reality_settings' => null,
            'multiplex' => null,
            'utls' => [
                'enabled' => true,
                'fingerprint' => 'chrome',
            ],
        ];
    }

    public function createNode(CfDomain $domain, string $hostname, string $nodeName, array $groupIds): int
    {
        $now = date('Y-m-d H:i:s');
        $maxSort = (int) DB::table('v2_server')->max('sort');

        return (int) DB::table('v2_server')->insertGetId([
            'type' => 'vless',
            'code' => 'cf-xb-' . $domain->id,
            'parent_id' => null,
            'machine_id' => null,
            'group_ids' => json_encode(array_values(array_map('strval', $groupIds)), JSON_UNESCAPED_SLASHES),
            'route_ids' => '[]',
            'name' => $nodeName,
            'rate' => 1,
            'transfer_enable' => null,
            'u' => 0,
            'd' => 0,
            'tags' => '[]',
            'host' => $hostname,
            'port' => '443',
            'server_port' => 443,
            'protocol_settings' => json_encode(self::protocolSettings($hostname), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'show' => 0,
            'enabled' => 0,
            'sort' => $maxSort + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function owned(CfDomain $domain): \Illuminate\Database\Query\Builder
    {
        return DB::table('v2_server')->where('id', $domain->xboard_server_id)
            ->where('code', 'cf-xb-' . $domain->id)->where('type', 'vless')
            // The dial address can point at a CDN. The Worker identity stays in WS and TLS.
            ->where('protocol_settings->network_settings->headers->Host', $domain->hostname)
            ->where('protocol_settings->tls_settings->server_name', $domain->hostname);
    }

    public function assertOwnership(CfDomain $domain): void
    {
        if ($domain->xboard_server_id && !$this->owned($domain)->exists()) {
            throw new \RuntimeException('CF 节点关联不匹配，已停止操作，请核对节点记录');
        }
    }

    public function setConnectionHost(int $domainId, int $serverId, string $host): void
    {
        $host = trim($host);
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            if (preg_match('/^[0-9.]+$/D', $host)) {
                throw new \InvalidArgumentException('请填写有效的 IP 地址或完整域名');
            }
            $host = (new NodeManager())->validateHostname($host);
        }

        DB::transaction(function () use ($domainId, $serverId, $host) {
            $domain = CfDomain::lockForUpdate()->find($domainId);
            if (!$domain || (int) $domain->xboard_server_id !== $serverId || $domain->deploy_status === 'deleting') {
                throw new \DomainException('节点已变更或正在删除，请刷新列表');
            }
            $node = $this->owned($domain)->lockForUpdate()->first(['host']);
            if (!$node) {
                throw new \DomainException('托管节点的 WS Host 或 SNI 与插件绑定不一致，请核对节点配置');
            }
            if ($node->host !== $host) {
                $this->owned($domain)->update(['host' => $host, 'updated_at' => now()]);
            }
        });
    }

    public function updateNode(CfDomain $domain): void
    {
        $this->assertOwnership($domain);
        $enabled = $domain->deployed_at !== null && $domain->enabled;
        $hostname = $domain->hostname;
        $nodeName = $domain->node_name;
        $groupIds = $domain->group_ids;
        $this->owned($domain)->update([
            'name' => $nodeName,
            'group_ids' => json_encode(array_values(array_map('strval', $groupIds)), JSON_UNESCAPED_SLASHES),
            'port' => '443',
            'server_port' => 443,
            'protocol_settings' => json_encode(self::protocolSettings($hostname), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'enabled' => $enabled ? 1 : 0,
            'show' => $enabled ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function setEnabled(CfDomain $domain): void
    {
        $this->assertOwnership($domain);
        $enabled = $domain->deployed_at !== null && $domain->enabled;
        $this->owned($domain)->update([
            'enabled' => $enabled ? 1 : 0,
            'show' => $enabled ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function deleteNode(CfDomain $domain): void
    {
        if ($domain->xboard_server_id) {
            $this->assertOwnership($domain);
            $this->owned($domain)->delete();
        }
    }

    /**
     * @return array{online: int, online_conn: int, is_online: bool, u: int, d: int}
     */
    public function status(?int $serverId): array
    {
        $empty = ['online' => 0, 'online_conn' => 0, 'is_online' => false, 'u' => 0, 'd' => 0];
        if (!$serverId) {
            return $empty;
        }

        try {
            $server = \App\Models\Server::find($serverId);
            if (!$server) {
                return $empty;
            }

            return [
                'online' => (int) ($server->online ?? 0),
                'online_conn' => (int) ($server->online_conn ?? 0),
                'is_online' => (bool) ($server->is_online ?? false),
                'u' => (int) ($server->u ?? 0),
                'd' => (int) ($server->d ?? 0),
            ];
        } catch (\Throwable $e) {
            return $empty;
        }
    }
}
