<?php

namespace Plugin\WecomDailyRevenue;

use App\Models\Order;
use App\Services\Plugin\AbstractPlugin;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Plugin\WecomDailyRevenue\Jobs\SendOrderPayment;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        $this->listen('order.open.after', [$this, 'queuePaymentNotification']);
    }

    public function queuePaymentNotification(Order $order): void
    {
        if (!DailyRevenue::acceptsPayment($order)) {
            return;
        }

        try {
            // Never make the webhook call inside the payment or activation flow.
            SendOrderPayment::dispatch((int) $order->id);
        } catch (\Throwable $e) {
            Log::warning('Could not enqueue WeCom order payment delivery', [
                'order_id' => $order->id,
                'error_type' => $e::class,
            ]);
        }
    }

    public function schedule(Schedule $schedule): void
    {
        if (!$this->getConfig('webhook_secret')) {
            return;
        }

        $schedule->call(fn () => in_array((new DailyRevenue())->sendDay(DailyRevenue::yesterday()), ['sent', 'already_sent'], true))
            ->name('wecom-daily-revenue')
            ->timezone(DailyRevenue::TIMEZONE)
            ->dailyAt($this->getConfig('send_time', '09:00'))
            ->onOneServer();
    }
}
