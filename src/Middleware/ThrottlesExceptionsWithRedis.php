<?php

namespace Laravel\Horizon\Middleware;

use Illuminate\Queue\Middleware\ThrottlesExceptionsWithRedis as BaseThrottlesExceptionsWithRedis;

class ThrottlesExceptionsWithRedis extends BaseThrottlesExceptionsWithRedis
{
    use RecordsThrottledExceptions;
}
