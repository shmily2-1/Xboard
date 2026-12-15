<?php

namespace Plugin\WecomDailyRevenue\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Plugin\WecomDailyRevenue\DailyRevenue;

class SendOrderPayment implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 25;
    public int $backoff = 10;

    public function __construct(public readonly int $orderId)
    {
        // Reuse the existing notification worker, not the order processing worker.
        $this->onConnection('redis')->onQueue('send_telegram')->afterCommit();
    }

    public static function dispatch(int $orderId): void
    {
        app(Dispatcher::class)->dispatch(new self($orderId));
    }

    public function handle(DailyRevenue $revenue): void
    {
        $revenue->sendOrder($this->orderId);
    }
}
