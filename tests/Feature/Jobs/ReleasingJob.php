<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Queue\InteractsWithQueue;

class ReleasingJob
{
    use InteractsWithQueue;

    public function handle()
    {
        $this->release(10);
    }
}
