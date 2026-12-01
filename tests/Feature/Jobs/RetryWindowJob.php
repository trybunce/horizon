<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use RuntimeException;

class RetryWindowJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public $window = 60, public $throws = false)
    {
    }

    public function handle()
    {
        if ($this->throws) {
            throw new RuntimeException('Attempt failed');
        }
    }

    public function retryUntil()
    {
        return Carbon::now()->addSeconds($this->window);
    }
}
