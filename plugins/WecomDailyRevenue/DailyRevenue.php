<?php

namespace Plugin\WecomDailyRevenue;

use App\Models\Order;
use App\Models\Plugin;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class DailyRevenue
{
    public const CODE = 'wecom_daily_revenue';
    public const TIMEZONE = 'Asia/Shanghai';

    public static function yesterday(): CarbonImmutable
    {
        return CarbonImmutable::today(self::TIMEZONE)->subDay();
    }

    public function settings(): array
    {
        $config = Plugin::query()->where('code', self::CODE)->value('config');

        return json_decode($config ?? '{}', true, 512, JSON_THROW_ON_ERROR) ?: [];
    }

    public function summarize(CarbonImmutable $day): array
    {
        $start = $day->setTimezone(self::TIMEZONE)->startOfDay();
        $end = $start->addDay();
        // A gateway payment must have a payment method and a real callback reference.
        // Xboard's free checkout has total_amount = 0; the admin action uses manual_operation.
        $manual = "callback_no = 'manual_operation'";
        $online = "payment_id > 0 AND total_amount > 0 AND callback_no IS NOT NULL AND callback_no NOT IN ('', 'manual_operation')";
        $row = Order::query()
            ->where('paid_at', '>=', $start->timestamp)
            ->where('paid_at', '<', $end->timestamp)
            ->whereIn('status', [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED])
            ->toBase()
            ->selectRaw("COALESCE(SUM(CASE WHEN {$online} THEN total_amount ELSE 0 END), 0) AS online_amount")
            ->selectRaw("COUNT(CASE WHEN {$online} THEN 1 END) AS online_count")
            ->selectRaw('COALESCE(SUM(balance_amount), 0) AS balance_amount')
            ->selectRaw("COALESCE(SUM(CASE WHEN {$manual} THEN total_amount ELSE 0 END), 0) AS manual_amount")
            ->selectRaw("COALESCE(SUM(CASE WHEN {$online} THEN handling_amount ELSE 0 END), 0) AS handling_amount")
            ->first();

        return [
            'online_amount' => (int) $row->online_amount,
            'online_count' => (int) $row->online_count,
            'balance_amount' => (int) $row->balance_amount,
            'manual_amount' => (int) $row->manual_amount,
            'handling_amount' => (int) $row->handling_amount,
        ];
    }

    public function format(array $totals, bool $test = false): string
    {
        $cents = $totals['online_amount'];
        $amount = sprintf('%s%d.%02d', $cents < 0 ? '-' : '', abs(intdiv($cents, 100)), abs($cents % 100));
        $title = $test ? '【测试】DORO业务' : 'DORO业务';

        return implode("\n", [
            $title,
            "昨日营业额：{$amount}元",
            "支付订单数：{$totals['online_count']} 单",
        ]);
    }

    public function sendTest(): array
    {
        $day = self::yesterday();
        $date = $day->toDateString();
        // Separate from the formal delivery state: a test cannot suppress the scheduled report.
        if (!Cache::store('redis')->add('plugin:wecom-daily-revenue:test-cooldown', true, 20)) {
            return ['status' => 'rate_limited', 'date' => $date];
        }

        $status = $this->post('text', $this->format($this->summarize($day), test: true));
        Log::info('WeCom revenue test delivery', ['date' => $date, 'status' => $status]);

        return ['status' => $status, 'date' => $date];
    }

    public function sendDay(CarbonImmutable $day, bool $confirmUncertain = false): string
    {
        if ($day->setTimezone(self::TIMEZONE)->startOfDay()->gt(self::yesterday())) {
            throw new \InvalidArgumentException('不能推送尚未结束的日期');
        }

        $date = $day->setTimezone(self::TIMEZONE)->toDateString();
        $cache = Cache::store('redis');
        $key = 'plugin:wecom-daily-revenue:delivery:' . $date;
        $lock = $cache->lock($key . ':lock', 90);
        if (!$lock->get()) {
            return 'busy';
        }

        try {
            $previous = $cache->get($key);
            if ($previous === 'sent') {
                return 'already_sent';
            }
            if (in_array($previous, ['uncertain', 'sending'], true) && !$confirmUncertain) {
                return 'uncertain';
            }

            $message = $this->format($this->summarize($day));
            $expires = now()->addDays(90);
            if (!$cache->put($key, 'sending', $expires)) {
                throw new \RuntimeException('无法写入日报发送状态');
            }
            $status = $this->post('text', $message);
            if (!$cache->put($key, $status, $expires)) {
                throw new \RuntimeException('无法写入日报发送结果');
            }
            if ($status === 'sent') {
                Log::info('WeCom revenue delivery', ['date' => $date, 'status' => $status]);
            } else {
                Log::warning('WeCom revenue delivery', ['date' => $date, 'status' => $status]);
            }

            return $status;
        } finally {
            $lock->release();
        }
    }

    protected function post(string $kind, string $message): string
    {
        try {
            $secret = $this->settings()['webhook_secret'] ?? '';
            $url = $secret !== '' ? Crypt::decryptString($secret) : '';
            $schema = json_decode(file_get_contents(__DIR__ . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
            $rules = array_merge(['required', 'string'], $schema['config']['webhook_secret']['rules']);
            if (Validator::make(['value' => $url], ['value' => $rules])->fails()) {
                return 'not_configured';
            }
        } catch (\Throwable) {
            return 'not_configured';
        }

        try {
            $request = Http::asJson()->acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(10);
            if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
                // The Windows PHP build may not ship a PEM bundle; keep TLS verification on.
                $request->withOptions(['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]);
            }
            $response = $request->post($url, ['msgtype' => $kind, $kind => ['content' => $message]]);
            $code = $response->json('errcode');
            if ($response->successful() && ($code === 0 || $code === '0')) {
                return 'sent';
            }
            if ($response->successful() && (is_int($code) || (is_string($code) && ctype_digit($code)))) {
                Log::warning('WeCom rejected a message', ['errcode' => (int) $code]);
                return 'rejected:' . (int) $code;
            }
            Log::warning('WeCom message delivery not confirmed', ['http_status' => $response->status()]);
        } catch (\Throwable) {
            // HTTP exceptions can contain the full URL; never log the original exception.
            Log::warning('WeCom message delivery not confirmed due to a transport error');
        }

        return 'uncertain';
    }
}
