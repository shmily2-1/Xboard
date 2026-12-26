<?php

namespace Plugin\WecomNodeStatus;

use App\Models\Plugin as PluginRecord;
use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\{Bus, Cache, Crypt, Http, Log, Validator};
use Plugin\WecomNodeStatus\Jobs\SendNodeStatus;

final class NodeMonitor
{
    public const CODE = 'wecom_node_status';
    public const STATE = 'wecom_node_status:v1';
    private const DEFAULT_HOLD_MINUTES = 1;
    private const MIN_HOLD_MINUTES = 1;
    private const MAX_HOLD_MINUTES = 30;
    private const MAX_PER_MINUTE = 18;

    private function nodes(): Builder
    {
        // Older Xboard nodes have enabled=NULL. The switch in the node list is show.
        return Server::query()->where('show', true)
            ->where(fn (Builder $q) => $q->whereNull('enabled')->orWhere('enabled', true));
    }

    private function settings(): array
    {
        $json = PluginRecord::query()->where('code', self::CODE)->where('is_enabled', true)->value('config');
        $settings = json_decode($json ?? '{}', true);
        return is_array($settings) ? $settings : [];
    }

    private function secret(): ?string
    {
        $secret = $this->settings()['webhook_secret'] ?? null;
        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    private static function holdSeconds(array $settings, bool $online): int
    {
        $key = $online ? 'recovery_hold_minutes' : 'offline_hold_minutes';
        $minutes = filter_var($settings[$key] ?? self::DEFAULT_HOLD_MINUTES, FILTER_VALIDATE_INT);
        $minutes = $minutes === false ? self::DEFAULT_HOLD_MINUTES : $minutes;
        $minutes = min(self::MAX_HOLD_MINUTES, max(self::MIN_HOLD_MINUTES, $minutes));
        return $minutes * 60;
    }

    private function save(array $state): void
    {
        if (!Cache::forever(self::STATE, $state)) {
            throw new \RuntimeException('Cannot persist WeCom node monitor state');
        }
    }

    public function clear(): void
    {
        Cache::lock(self::STATE . ':lock', 30)->block(5, fn () => Cache::forget(self::STATE));
    }

    public function scan(): void
    {
        $jobs = Cache::lock(self::STATE . ':lock', 30)->get(function () {
            $settings = $this->settings();
            if (empty($settings['webhook_secret'])) {
                return [];
            }
            $state = Cache::get(self::STATE, []);
            $now = now()->timestamp;
            $next = $jobs = [];
            foreach ($this->nodes()->get(['id', 'type', 'parent_id']) as $node) {
                $id = (int) $node->id;
                $online = $node->available_status !== Server::STATUS_OFFLINE;
                // Initial online is silent. A node already down must still stay down for a minute.
                $entry = $state['nodes'][$id] ?? ['online' => true];
                if ($online === $entry['online']) {
                    unset($entry['since']);
                } else {
                    // The candidate is always the opposite of the last confirmed state.
                    if (!isset($entry['since'])) {
                        $check = $node->last_check_at;
                        $edge = $check ? $check + ($online ? 0 : Server::CHECK_INTERVAL) : $now;
                        $previous = isset($state['nodes'][$id]) ? $state['checked_at'] : $now;
                        $entry['since'] = min($now, max($previous, $edge));
                    }
                    if ($now - $entry['since'] >= self::holdSeconds($settings, $online)) {
                        $entry['online'] = $online;
                        unset($entry['since']);
                        if (isset($entry['pending'])) {
                            // A complete reversal before dispatch cancels both stale messages.
                            unset($entry['pending'], $entry['queued_at']);
                        } else {
                            $entry['pending'] = bin2hex(random_bytes(16));
                        }
                    }
                }
                if (isset($entry['pending']) && $now - ($entry['queued_at'] ?? 0) >= 60) {
                    $jobs[] = new SendNodeStatus($id, $entry['pending']);
                    $entry['queued_at'] = $now;
                }
                $next[$id] = $entry;
            }
            // Replacing the map also forgets deleted and switched-off nodes.
            $state['nodes'] = $next;
            $state['checked_at'] = $now;
            $this->save($state);
            return $jobs;
        });

        foreach ($jobs ?: [] as $job) {
            try {
                Bus::dispatch($job);
            } catch (\Throwable) {
                // Pending events are picked up on the next scan until a worker claims them.
                Log::warning('WeCom node notification enqueue failed', ['node_id' => $job->nodeId]);
            }
        }
    }

    public function deliver(int $id, string $event): void
    {
        $claim = Cache::lock(self::STATE . ':lock', 30)->block(5, function () use ($id, $event) {
            $state = Cache::get(self::STATE, []);
            if (($state['nodes'][$id]['pending'] ?? null) !== $event) {
                return null;
            }
            $secret = $this->secret();
            if (!$secret || !$this->nodes()->whereKey($id)->exists()) {
                unset($state['nodes'][$id]);
                $this->save($state);
                return null;
            }
            $now = now()->timestamp;
            $recent = array_filter($state['attempts'] ?? [], fn ($ts) => $ts > $now - 60);
            if (count($recent) >= self::MAX_PER_MINUTE) {
                return null; // Leave the event pending for the following scan.
            }
            $state['attempts'] = [...$recent, $now];
            // Commit before HTTP: a redelivered job or ambiguous timeout must not duplicate a message.
            unset($state['nodes'][$id]['pending'], $state['nodes'][$id]['queued_at']);
            $this->save($state);
            return [$secret, $state['nodes'][$id]['online']];
        });
        if (!$claim) {
            return;
        }
        [$secret, $online] = $claim;
        $message = ($online ? '服务恢复：' : '服务掉线：') . $id;
        $result = $this->post($secret, $message);
        if ($result !== 'sent') {
            Log::warning('WeCom node notification not confirmed', [
                'node_id' => $id, 'online' => $online, 'result' => $result,
            ]);
        }
    }

    private function post(string $secret, string $message): string
    {
        try {
            $url = Crypt::decryptString($secret);
            $schema = json_decode(file_get_contents(__DIR__ . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
            $rules = ['required', 'string', ...$schema['config']['webhook_secret']['rules']];
            if (Validator::make(['url' => $url], ['url' => $rules])->fails()) {
                return 'invalid_config';
            }
            $request = Http::asJson()->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(10);
            if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
                $request->withOptions(['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]);
            }
            $response = $request->post($url, ['msgtype' => 'text', 'text' => ['content' => $message]]);
            $code = $response->json('errcode');
            if ($response->successful() && ($code === 0 || $code === '0')) {
                return 'sent';
            }
            return is_numeric($code) ? 'rejected:' . (int) $code : 'unconfirmed';
        } catch (\Throwable) {
            // Transport exceptions can include the webhook URL.
            return 'unconfirmed';
        }
    }
}
