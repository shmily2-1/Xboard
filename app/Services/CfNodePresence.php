<?php

namespace App\Services;

use App\Models\Server;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** Each CF isolate reports only its local users, never a node-wide snapshot. */
final class CfNodePresence
{
    private function __construct(private readonly Server $node) {}

    public static function forNode(Server $node): ?self
    {
        if ($node->type !== Server::TYPE_VLESS || $node->parent_id
            || !preg_match('/^cf-xb-([1-9][0-9]*)$/D', (string) $node->code, $match)) {
            return null;
        }

        // Share one lookup across both counters and all nodes in a list request.
        $bindings = Cache::memo()->remember('cf:presence:v1:bindings', 15, static function () {
            return DB::getSchemaBuilder()->hasTable('cf_domains')
                ? DB::table('cf_domains')->whereNotNull('xboard_server_id')->pluck('id', 'xboard_server_id')->all()
                : [];
        });
        return (string) ($bindings[$node->id] ?? '') === $match[1] ? new self($node) : null;
    }

    private function key(): string
    {
        return 'cf:presence:v1:' . $this->node->id . ':users';
    }

    public function record(array $alive): void
    {
        $ids = [];
        foreach ($alive as $uid => $ips) {
            if (is_int($uid) && $uid > 0 && !empty($ips)) {
                $ids[] = $uid;
            }
        }
        if (!$ids || $this->node->enabled === false) {
            return;
        }

        // Redis 5: compare scores atomically so a delayed writer cannot move a user backwards.
        Redis::eval(<<<'LUA'
            local now, ttl = tonumber(ARGV[1]), tonumber(ARGV[2])
            redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', '(' .. (now - ttl))
            for i = 3, #ARGV do
                local previous = redis.call('ZSCORE', KEYS[1], ARGV[i])
                if not previous or tonumber(previous) < now then
                    redis.call('ZADD', KEYS[1], now, ARGV[i])
                end
            end
            return redis.call('EXPIRE', KEYS[1], ttl + 1)
            LUA, 1, $this->key(), now()->timestamp, Server::CHECK_INTERVAL, ...$ids);
    }

    public function users(): int
    {
        if ($this->node->enabled === false || !$this->node->is_online) {
            return 0;
        }
        return (int) Redis::zcount($this->key(), now()->timestamp - Server::CHECK_INTERVAL, '+inf');
    }

    /** Estimate from each active account's latest report, not a sum of repeated heartbeats. */
    public function connections(): int
    {
        if ($this->node->enabled === false || !$this->node->is_online) {
            return 0;
        }
        $ids = Redis::zrangebyscore($this->key(), now()->timestamp - Server::CHECK_INTERVAL, '+inf');
        $total = 0;
        foreach (array_chunk($ids, 500) as $batch) {
            $keys = array_map(fn ($uid) => CacheKey::get("USER_ONLINE_CONN_{$this->node->type}_{$this->node->id}", $uid), $batch);
            foreach (Cache::many($keys) as $count) {
                $total += max(0, (int) $count);
            }
        }
        return $total;
    }
}
