<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use RuntimeException;

class RetryingJob
{
    public $tries = 3;

    public function handle()
    {
        throw new RuntimeException('Attempt failed');
    }
}
