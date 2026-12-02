<?php

namespace Laravel\Horizon\Middleware;

use Illuminate\Queue\Middleware\ThrottlesExceptions as BaseThrottlesExceptions;

class ThrottlesExceptions extends BaseThrottlesExceptions
{
    use RecordsThrottledExceptions;
}
