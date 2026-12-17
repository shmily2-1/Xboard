<?php

namespace Plugin\CfNodeManager\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Plugin\CfNodeManager\Services\WorkerDeployer;

class DeployCfNodeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 180;

    public function __construct(public int $domainId, public string $action = 'deploy')
    {
        $this->onConnection('cf_deploy')->onQueue('cf_deploy');
    }

    public function handle(): void
    {
        // Long-lived workers must check the current state, not their boot-time plugin list.
        if (!\App\Models\Plugin::where('code', 'cf_node_manager')->where('is_enabled', true)->exists()) {
            return;
        }
        (new WorkerDeployer())->deploy($this->domainId, $this->action);
    }
}
