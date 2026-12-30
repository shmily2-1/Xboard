<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ServerSave;
use App\Services\V2bX\KeyGenerator;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\ServerGroup;
use App\Services\ServerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ManageController extends Controller
{
    private const CF_MANAGED = [409, 'CF 托管节点请在「CF 账号与节点」中操作'];

    // Both the reserved code and the reverse link must identify the same node.
    private function cfDomainId(Server $server): ?int
    {
        if (!preg_match('/^cf-xb-([1-9][0-9]*)$/D', (string) $server->code, $match)
            || !DB::getSchemaBuilder()->hasTable('cf_domains')) {
            return null;
        }
        return DB::table('cf_domains')->where('id', $match[1])->where('xboard_server_id', $server->id)->exists()
            ? (int) $match[1] : null;
    }

    private function applyCfSwitch(Server $server, array $changes): bool
    {
        $id = $this->cfDomainId($server);
        if ($id === null) {
            return false;
        }
        if (array_key_exists('machine_id', $changes) || !isset($changes['show']) && !isset($changes['enabled'])
            || (isset($changes['show'], $changes['enabled']) && (bool) $changes['show'] !== (bool) $changes['enabled'])
            || !class_exists(\Plugin\CfNodeManager\Services\NodeManager::class)
            || !DB::table('v2_plugins')->where('code', 'cf_node_manager')->where('is_enabled', true)->exists()) {
            throw new ApiException(self::CF_MANAGED[1], 409);
        }
        app(\Plugin\CfNodeManager\Services\NodeManager::class)->toggle(
            $id, (bool) ($changes['show'] ?? $changes['enabled']), (int) $server->id
        );
        return true;
    }

    public function getNodes(Request $request)
    {
        $servers = ServerService::getAllServers();
        $todayStart = strtotime(date('Y-m-d'));
        $tomorrowStart = strtotime('+1 day', $todayStart);
        $todayTraffic = StatServer::query()
            ->selectRaw('server_id, SUM(u) AS today_u, SUM(d) AS today_d')
            ->where('record_type', 'd')
            ->where('record_at', '>=', $todayStart)
            ->where('record_at', '<', $tomorrowStart)
            ->whereIn('server_id', $servers->modelKeys())
            ->groupBy('server_id')
            ->get()
            ->keyBy('server_id');
        $bindings = $servers->contains(fn ($node) => str_starts_with((string) $node->code, 'cf-xb-'))
            && DB::getSchemaBuilder()->hasTable('cf_domains')
            ? DB::table('cf_domains')->whereNotNull('xboard_server_id')->pluck('id', 'xboard_server_id') : collect();
        $servers = $servers->map(function ($item) use ($bindings, $todayTraffic) {
            $traffic = $todayTraffic->get($item->id);
            $item['today_u'] = (int) ($traffic->today_u ?? 0);
            $item['today_d'] = (int) ($traffic->today_d ?? 0);
            if ($bindings->has($item->id) && $item->code === 'cf-xb-' . $bindings->get($item->id)) {
                $item['cf_managed'] = true;
            }
            $item['groups'] = ServerGroup::whereIn('id', $item['group_ids'] ?? [])->get(['name', 'id']);
            $item['parent'] = $item->parent;
            return $item;
        });
        return $this->success($servers);
    }

    public function sort(Request $request)
    {
        ini_set('post_max_size', '1m');
        $params = $request->validate([
            '*.id' => 'numeric',
            '*.order' => 'numeric'
        ]);

        try {
            DB::beginTransaction();
            collect($params)->each(function ($item) {
                if (isset($item['id']) && isset($item['order'])) {
                    Server::where('id', $item['id'])->update(['sort' => $item['order']]);
                }
            });
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '保存失败']);

        }
        return $this->success(true);
    }

    private function saveCfHost(int $domainId, Server $server, mixed $host)
    {
        if (!class_exists(\Plugin\CfNodeManager\Services\XboardNodeManager::class)
            || !DB::table('v2_plugins')->where('code', 'cf_node_manager')->where('is_enabled', true)->exists()) {
            return $this->fail([409, '请先启用 Cloudflare 多账号节点管理插件']);
        }
        if (!is_string($host)) {
            return $this->fail([422, '节点地址必须是域名或 IP 地址']);
        }
        try {
            // The native form submits the entire server. Only its dial address is editable here.
            app(\Plugin\CfNodeManager\Services\XboardNodeManager::class)->setConnectionHost(
                $domainId, (int) $server->id, $host
            );
            return $this->success(true);
        } catch (\InvalidArgumentException $e) {
            return $this->fail([422, $e->getMessage()]);
        } catch (\DomainException $e) {
            return $this->fail([409, $e->getMessage()]);
        }
    }

    public function save(ServerSave $request)
    {
        $params = $request->validated();
        if ($request->input('id')) {
            $server = Server::find($request->input('id'));
            if (!$server) {
                return $this->fail([400202, '服务器不存在']);
            }
            $domainId = $this->cfDomainId($server);
            if ($domainId !== null) {
                return $this->saveCfHost($domainId, $server, $params['host']);
            }
            try {
                $server->update($params);
                return $this->success(true);
            } catch (\Exception $e) {
                Log::error($e);
                return $this->fail([500, '保存失败']);
            }
        }

        try {
            Server::create($params);
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '创建失败']);
        }
    }

    public function update(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer',
            'show' => 'nullable|integer',
            'machine_id' => 'nullable|integer',
            'enabled' => 'nullable|boolean',
        ]);

        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        if ($request->has('cf_connection_host')) {
            $domainId = $this->cfDomainId($server);
            if ($domainId === null) {
                return $this->fail([409, '节点关联已变更，请刷新列表']);
            }
            return $this->saveCfHost($domainId, $server, $request->input('cf_connection_host'));
        }
        if ($this->applyCfSwitch($server, $params)) {
            return $this->success(true);
        }
        if (array_key_exists('show', $params)) {
            $server->show = (int) $params['show'];
        }
        if (array_key_exists('machine_id', $params)) {
            $server->machine_id = $params['machine_id'] ?: null;
        }
        if (array_key_exists('enabled', $params)) {
            $server->enabled = (bool) $params['enabled'];
        }

        if (!$server->save()) {
            return $this->fail([500, '保存失败']);
        }

        return $this->success(true);
    }

    /**
     * 删除
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function drop(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);
        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }
        if ($this->cfDomainId($server) !== null) {
            return $this->fail(self::CF_MANAGED);
        }
        if ($server->delete() === false) {
            return $this->fail([500, '删除失败']);
        }

        return $this->success(true);
    }

    /**
     * 批量删除节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function batchDelete(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $ids = $request->input('ids');
        if (empty($ids)) {
            return $this->fail([400, '请选择要删除的节点']);
        }

        try {
            $candidates = Server::whereIn('id', $ids)->where('code', 'like', 'cf-xb-%')->get(['id', 'code']);
            if ($candidates->contains(fn (Server $server) => $this->cfDomainId($server) !== null)) {
                return $this->fail(self::CF_MANAGED);
            }
            $deleted = Server::whereIn('id', $ids)->delete();
            if ($deleted === false) {
                return $this->fail([500, '批量删除失败']);
            }
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量删除失败']);
        }
    }

    /**
     * 重置节点流量
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function resetTraffic(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
        ]);

        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        try {
            $server->u = 0;
            $server->d = 0;
            $server->save();
            
            Log::info("Server {$server->id} ({$server->name}) traffic reset by admin");
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '重置失败']);
        }
    }

    /**
     * 批量重置节点流量
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function batchResetTraffic(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
        ]);

        $ids = $request->input('ids');
        if (empty($ids)) {
            return $this->fail([400, '请选择要重置的节点']);
        }

        try {
            Server::whereIn('id', $ids)->update([
                'u' => 0,
                'd' => 0,
            ]);
            
            Log::info("Servers " . implode(',', $ids) . " traffic reset by admin");
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量重置失败']);
        }
    }

    /**
     * 批量更新节点属性（show等）
     */
    public function batchUpdate(Request $request)
    {
        $params = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
            'show' => 'nullable|integer|in:0,1',
            'enabled' => 'nullable|boolean',
            'machine_id' => 'nullable|integer',
        ]);

        $ids = $params['ids'];
        if (empty($ids)) {
            return $this->fail([400, '请选择要更新的节点']);
        }

        $update = [];
        if (array_key_exists('show', $params) && $params['show'] !== null) {
            $update['show'] = (int) $params['show'];
        }
        if (array_key_exists('enabled', $params) && $params['enabled'] !== null) {
            $update['enabled'] = (bool) $params['enabled'];
        }
        if (array_key_exists('machine_id', $params)) {
            $update['machine_id'] = $params['machine_id'] ?: null;
        }

        if (empty($update)) {
            return $this->fail([400, '没有可更新的字段']);
        }

        try {
            $servers = Server::whereIn('id', $ids)->get();
            DB::transaction(function () use ($servers, $update) {
                /** @var Server $server */
                foreach ($servers as $server) {
                    if (!$this->applyCfSwitch($server, $update)) {
                        $server->update($update);
                    }
                }
            });
            return $this->success(true);
        } catch (ApiException $e) {
            return $this->fail([$e->getCode(), $e->getMessage()]);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '批量更新失败']);
        }
    }

    /**
     * 复制节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function copy(Request $request)
    {
        $server = Server::find($request->input('id'));
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }

        if ($this->cfDomainId($server) !== null) {
            return $this->fail(self::CF_MANAGED);
        }
        $copiedServer = $server->replicate();
        $copiedServer->show = 0;
        $copiedServer->code = null;
        $copiedServer->u = 0;
        $copiedServer->d = 0;
        $copiedServer->save();

        return $this->success(true);
    }

    /**
     * Generate ECH (Encrypted Client Hello) key pair.
     * Returns PEM-encoded ECH key (server-side) and ECH config (client-side).
     */
    public function generateEchKey(Request $request)
    {
        $publicName = $request->input('public_name', 'ech.example.com');
        if (strlen($publicName) < 1 || strlen($publicName) > 253) {
            throw new ApiException('public_name must be a valid domain (1-253 bytes)');
        }

        // Generate X25519 key pair
        $privateKey = random_bytes(32);
        $publicKey = sodium_crypto_scalarmult_base($privateKey);

        $configId = random_int(0, 255);

        // Build ECHConfigContents (draft-ietf-tls-esni-18)
        $contents = '';
        $contents .= pack('C', $configId);                // config_id
        $contents .= pack('n', 0x0020);                   // kem_id: DHKEM(X25519)
        $contents .= pack('n', 32) . $publicKey;          // public_key (length-prefixed)
        // cipher_suites: 2 suites × 4 bytes = 8 bytes
        $contents .= pack('n', 8);                        // cipher_suites byte length
        $contents .= pack('nn', 0x0001, 0x0001);          // HKDF-SHA256 + AES-128-GCM
        $contents .= pack('nn', 0x0001, 0x0003);          // HKDF-SHA256 + ChaCha20Poly1305
        $contents .= pack('C', 0);                        // max_name_length
        $contents .= pack('C', strlen($publicName)) . $publicName;
        $contents .= pack('n', 0);                        // extensions: empty

        // ECHConfig = version(2) + length(2) + contents
        $echConfig = pack('n', 0xfe0d) . pack('n', strlen($contents)) . $contents;

        // ECHConfigList = total_length(2) + configs
        $echConfigList = pack('n', strlen($echConfig)) . $echConfig;

        // ECH Keys = private_key_len(2) + key(32) + config_len(2) + config
        $echKeysPayload = pack('n', 32) . $privateKey . pack('n', strlen($echConfig)) . $echConfig;

        $keyPem = "-----BEGIN ECH KEYS-----\n"
            . chunk_split(base64_encode($echKeysPayload), 64, "\n")
            . "-----END ECH KEYS-----";

        $configPem = "-----BEGIN ECH CONFIGS-----\n"
            . chunk_split(base64_encode($echConfigList), 64, "\n")
            . "-----END ECH CONFIGS-----";

        return $this->success([
            'key' => $keyPem,
            'config' => $configPem,
        ]);
    }

    public function generateNodeKeys(Request $request)
    {
        $data = $request->validate([
            'kind' => 'required|in:x25519,vless_encryption,mlkem768,mldsa65,short_id,hy2_password,wireguard_psk,wireguard_keypair,mtproto_secret',
            'core' => 'nullable|in:xray,sing-box',
        ]);
        return $this->success(KeyGenerator::generate($data['kind'], $data['core'] ?? 'xray'));
    }
}
