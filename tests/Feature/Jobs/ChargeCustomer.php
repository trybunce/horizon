<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ChargeCustomer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 5;

    public $timeout = 30;

    public $backoff = [10, 60];

    public $maxExceptions = 2;

    public function __construct(
        public $invoice,
        public $apiToken,
    ) {
    }

    public function handle()
    {
        //
    }

    public function tags()
    {
        return ['billing', 'invoice:'.$this->invoice];
    }
}
