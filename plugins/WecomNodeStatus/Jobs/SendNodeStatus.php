<?php

namespace Plugin\WecomNodeStatus\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Plugin\WecomNodeStatus\NodeMonitor;

final class SendNodeStatus implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 25;

    public function __construct(public readonly int $nodeId, public readonly string $event)
    {
        $this->onConnection('redis')->onQueue('send_telegram');
    }

    public function handle(NodeMonitor $monitor): void
    {
        $monitor->deliver($this->nodeId, $this->event);
    }
}
