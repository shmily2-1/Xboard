<?php

namespace Plugin\WecomNodeStatus;

use App\Services\Plugin\AbstractPlugin;
use Illuminate\Console\Scheduling\Schedule;

final class Plugin extends AbstractPlugin
{
    public function schedule(Schedule $schedule): void
    {
        if ($this->getConfig('webhook_secret')) {
            $schedule->call(fn () => (new NodeMonitor())->scan())
                ->name('wecom-node-status')
                ->everyMinute()
                ->onOneServer()
                ->withoutOverlapping(2);
        }
    }

    public function cleanup(): void
    {
        (new NodeMonitor())->clear();
    }
}
