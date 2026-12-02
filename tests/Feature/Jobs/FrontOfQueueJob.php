<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Laravel\Horizon\InteractsWithFrontOfQueue;

class FrontOfQueueJob implements ShouldQueue
{
    use Dispatchable, InteractsWithFrontOfQueue, Queueable;

    public function __construct(public $orderId = null)
    {
        //
    }

    public function handle()
    {
        //
    }
}
