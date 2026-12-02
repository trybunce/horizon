<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;

class UnqueueableUniqueJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    public function handle()
    {
        //
    }

    public function uniqueId()
    {
        return 'unqueueable';
    }

    public function retryUntil()
    {
        return Carbon::now()->addSeconds(60);
    }
}
