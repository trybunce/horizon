<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;

class UniqueUntilProcessingJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public static $handled = 0;

    public function __construct(public $key = 'default', public $uniqueFor = 0, public $window = 60)
    {
    }

    public function handle()
    {
        static::$handled++;
    }

    public function uniqueId()
    {
        return $this->key;
    }

    public function retryUntil()
    {
        return Carbon::now()->addSeconds($this->window);
    }
}
