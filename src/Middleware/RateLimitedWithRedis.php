<?php

namespace Laravel\Horizon\Middleware;

use Illuminate\Queue\Middleware\RateLimitedWithRedis as BaseRateLimitedWithRedis;

class RateLimitedWithRedis extends BaseRateLimitedWithRedis
{
    use RecordsRateLimits;
}
