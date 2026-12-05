<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

class DeclinedChargeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public $invoice,
        public $apiToken = 'tok_live_secret',
    ) {
    }

    public function handle()
    {
        throw new RuntimeException("Card for invoice {$this->invoice} was declined");
    }
}
