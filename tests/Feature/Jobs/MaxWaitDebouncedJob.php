<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Queue\Attributes\DebounceFor;

#[DebounceFor(10, maxWait: 0)]
class MaxWaitDebouncedJob extends DebouncedJob
{
    //
}
