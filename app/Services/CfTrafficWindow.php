<?php

namespace App\Services;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Models\Server;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\V2bX\Meter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** One acknowledged, transactional CF batch. No changes to legacy /push or /report. */
final class CfTrafficWindow
{
    public static function accept(Server $node, string $batch, array $traffic): void
    {
        abort_unless($node->type === 'vless' && preg_match('/^cf-xb-[1-9][0-9]*$/D', (string) $node->code), 403);
        abort_unless(preg_match('/^cfw1-([0-9]{10})-([1-9][0-9]{1,4})-[a-f0-9]{32}$/D', $batch, $parts), 422);
        $start = (int) $parts[1];
        $period = (int) $parts[2];
        $at = CarbonImmutable::createFromTimestamp($start, 'Asia/Shanghai');
        $day = $at->startOfDay();
        $end = min($start + $period, $day->addDay()->timestamp);
        abort_unless($period >= 60 && $period <= 86400 && ($start - $day->timestamp) % $period === 0
            && $end <= time() && $start >= 1704067200 && $traffic && count($traffic) <= 500, 422);
        foreach ($traffic as $id => $pair) {
            abort_unless(is_int($id) && $id > 0 && $id <= 9007199254740991, 422);
        }
        DB::transaction(function () use ($node, $batch, $traffic, $day, $at, $end) {
            $locked = Server::whereKey($node->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->code === $node->code && $locked->type === 'vless'
                && DB::table('cf_domains')->where('id', substr($locked->code, 6))
                    ->where('xboard_server_id', $locked->id)->exists(), 403);
            Meter::once('cf-window:' . $locked->id, $batch, $traffic, function ($rows) use ($locked, $day, $at, $end) {
                $server = $locked->toArray();
                $server['rate'] = $locked->getCurrentRate($at);
                [$server, $protocol, $rows] = HookManager::filter('traffic.process.before', [$server, $locked->type, $rows]);
                [$server, $protocol, $rows] = HookManager::filter('traffic.before_process', [$server, $protocol, $rows]);
                $rows = Meter::validate($rows);
                $users = DB::table('v2_user')->whereIn('id', array_keys($rows))->orderBy('id')
                    ->lockForUpdate()->get(['id', 'group_id', 'last_reset_at'])->keyBy('id');
                $groups = array_map('intval', $locked->group_ids ?? []);
                $billable = [];
                foreach ($rows as $id => $pair) {
                    $user = $users->get($id);
                    // Deleted or reassigned accounts must not hold up the remaining subscribers.
                    if (!$user || !in_array((int) $user->group_id, $groups, true)) {
                        continue;
                    }
                    $billable[$id] = $pair;
                    // A delayed previous-period batch must not consume the freshly reset quota.
                    if ((int) $user->last_reset_at < $end) {
                        User::whereKey($id)->incrementEach([
                            'u' => (int) ($pair[0] * $server['rate']),
                            'd' => (int) ($pair[1] * $server['rate']),
                        ], ['t' => time()]);
                    }
                }
                (new StatUserJob($server, $billable, $protocol))->handleAt($day->timestamp);
                (new StatServerJob($server, $rows, $protocol))->handleAt($day->timestamp);
            });
        }, 3);
        // SADD is safe to repeat. An unavailable Redis delays the ACK, never repeats billing.
        Redis::sadd('traffic:pending_check', ...array_keys($traffic));
    }
}
