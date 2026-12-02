<?php

namespace Laravel\Horizon\Middleware;

use Illuminate\Queue\Middleware\RateLimited as BaseRateLimited;

class RateLimited extends BaseRateLimited
{
    use RecordsRateLimits;
}
