<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Queue\InteractsWithQueue;

class ReleasingNowJob
{
    use InteractsWithQueue;

    public $tries = 2;

    public function handle()
    {
        $this->release();
    }
}
