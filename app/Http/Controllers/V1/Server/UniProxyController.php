<?php

namespace App\Http\Controllers\V1\Server;

use App\Http\Controllers\Controller;
use App\Services\CfNodePresence;
use App\Services\DeviceStateService;
use App\Services\ServerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\AcceptHeader;

class UniProxyController extends Controller
{
    public function __construct(
        private readonly DeviceStateService $deviceStateService
    ) {
    }

    private function getNodeInfo(Request $request)
    {
        return $request->attributes->get('node_info');
    }

    public function user(Request $request)
    {
        ini_set('memory_limit', -1);
        $node = $this->getNodeInfo($request);
        $cfAuthEndpoint = $request->is('api/v2/server/user') && CfNodePresence::forNode($node) !== null;

        ServerService::touchNode($node);

        if ($cfAuthEndpoint) {
            $json = $this->cachedCfAuthUsersJson($node);
            if (!is_string($json)) {
                return response('Service Unavailable', 503)->header('Retry-After', '2');
            }
        } else {
            $response = ['users' => ServerService::getAvailableUsers($node)];
            $json = json_encode($response);
        }
        if (!is_string($json)) {
            return response()->json(['error' => 'Unable to encode user list'], 500);
        }
        $eTag = sha1($json);
        if (str_contains($request->header('If-None-Match', ''), $eTag)) {
            return response(null, 304);
        }

        // Only the plugin's authenticated V2 user list can opt into compression.
        // Keep the exact JSON and the same validator for existing conditional requests.
        if ($cfAuthEndpoint && strlen($json) >= 1024 && function_exists('gzencode')
            && $request->header('Accept') === 'application/json'
            && AcceptHeader::fromString(strtolower($request->header('Accept-Encoding', '')))->get('gzip')?->getQuality() > 0) {
            $compressed = gzencode($json, 4);
            if ($compressed !== false && strlen($compressed) < strlen($json)) {
                return response($compressed, 200, [
                    'Content-Type' => 'application/json', 'Content-Encoding' => 'gzip',
                    'Vary' => 'Accept-Encoding', 'Cache-Control' => 'private, no-store',
                    'ETag' => 'W/"' . $eTag . '"',
                ]);
            }
        }

        return response($cfAuthEndpoint ? $json : $response)->header('ETag', "\"{$eTag}\"");
    }

    /**
     * CF Workers share this short-lived encoded auth snapshot across isolates. A Redis
     * lock prevents simultaneous 600k-user scans when many edge isolates refresh together.
     */
    private function cachedCfAuthUsersJson($node): ?string
    {
        $groups = array_values(array_map('strval', (array) ($node->group_ids ?? [])));
        sort($groups, SORT_STRING);
        $key = 'cf:auth-users:v1:' . $node->id . ':' . hash('sha256', serialize([
            $groups, (string) $node->type, (string) $node->code, (string) ($node->backend_profile ?? ''),
        ]));
        $cache = Cache::store('redis');
        $json = $cache->get($key);
        if (is_string($json)) {
            return $json;
        }

        $lock = $cache->lock($key . ':build', 45);
        if ($lock->get()) {
            try {
                $json = $cache->get($key);
                if (is_string($json)) {
                    return $json;
                }
                $json = json_encode(['users' => ServerService::getAvailableUsers($node)]);
                if (is_string($json)) {
                    $cache->put($key, $json, 30);
                }
                return is_string($json) ? $json : null;
            } finally {
                $lock->release();
            }
        }

        // Wait for the single in-flight snapshot rather than launching another full scan.
        $deadline = microtime(true) + 24;
        do {
            usleep(100000);
            $json = $cache->get($key);
            if (is_string($json)) {
                return $json;
            }
        } while (microtime(true) < $deadline);

        return null;
    }

    public function push(Request $request)
    {
        $res = json_decode(request()->getContent(), true);
        if (!is_array($res)) {
            return $this->fail([422, 'Invalid data format']);
        }

        $node = $this->getNodeInfo($request);
        ServerService::touchNode($node);

        if ($node->backend_profile === 'v2bx-extended' && $request->header('X-Traffic-Batch')) {
            $batch = $request->header('X-Traffic-Batch');
            \App\Services\V2bX\Meter::node($node, $batch, $res);
            return $this->success(true)->header('X-Traffic-Ack', $batch);
        }
        ServerService::processTraffic($node, $res);

        return $this->success(true);
    }

    public function config(Request $request)
    {
        $node = $this->getNodeInfo($request);
        ServerService::touchNode($node);
        $response = ServerService::buildNodeConfig($node);

        $response['base_config'] = [
            'push_interval' => (int) admin_setting('server_push_interval', 60),
            'pull_interval' => (int) admin_setting('server_pull_interval', 60)
        ];

        $eTag = sha1(json_encode($response));
        if (str_contains($request->header('If-None-Match', ''), $eTag)) {
            return response(null, 304);
        }
        return response($response)->header('ETag', "\"{$eTag}\"");
    }

    public function alivelist(Request $request): JsonResponse
    {
        $node = $this->getNodeInfo($request);
        $deviceLimitUsers = ServerService::getAvailableUsers($node)
            ->where('device_limit', '>', 0);

        $alive = $this->deviceStateService->getAliveList(collect($deviceLimitUsers));

        return response()->json(['alive' => (object) $alive]);
    }

    public function alive(Request $request): JsonResponse
    {
        $node = $this->getNodeInfo($request);
        $data = json_decode(request()->getContent(), true);
        if ($data === null) {
            return response()->json(['error' => 'Invalid online data'], 400);
        }

        ServerService::touchNode($node);
        ServerService::processAlive($node, $data);

        return response()->json(['data' => true]);
    }

    public function status(Request $request): JsonResponse
    {
        $node = $this->getNodeInfo($request);

        $data = $request->validate([
            'cpu' => 'required|numeric|min:0|max:100',
            'mem.total' => 'required|integer|min:0',
            'mem.used' => 'required|integer|min:0',
            'swap.total' => 'required|integer|min:0',
            'swap.used' => 'required|integer|min:0',
            'disk.total' => 'required|integer|min:0',
            'disk.used' => 'required|integer|min:0',
        ]);

        ServerService::touchNode($node);
        ServerService::processStatus($node, $data);

        return response()->json(['data' => true, 'code' => 0, 'message' => 'success']);
    }
}
