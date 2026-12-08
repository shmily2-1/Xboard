<?php

namespace Plugin\WecomDailyRevenue;

use App\Services\Plugin\AbstractPlugin;
use Illuminate\Console\Scheduling\Schedule;

class Plugin extends AbstractPlugin
{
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
