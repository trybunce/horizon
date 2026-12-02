<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited as FrameworkRateLimited;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Middleware\RateLimited;
use Laravel\Horizon\Middleware\RateLimitedWithRedis;
use Laravel\Horizon\Middleware\ThrottlesExceptions;
use Laravel\Horizon\Middleware\ThrottlesExceptionsWithRedis;
use Laravel\Horizon\Middleware\WithoutOverlapping;
use RuntimeException;

class MiddlewareJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 5;

    public static $ran = 0;

    public static $locksWhileRunning = [];

    public function __construct(public $scenario, public $throws = false)
    {
    }

    public function middleware()
    {
        // Laravel 10 throttles exceptions for a number of minutes instead of seconds...
        $decay = property_exists(ThrottlesExceptions::class, 'decaySeconds') ? 60 : 1;

        return match ($this->scenario) {
            'rate_limited' => [new RateLimited('test')],
            'rate_limited_drop' => [(new RateLimited('test'))->dontRelease()],
            'rate_limited_redis' => [(new RateLimitedWithRedis('test'))->releaseAfter(30)],
            'framework_rate_limited' => [new FrameworkRateLimited('test')],
            'overlap' => [(new WithoutOverlapping('shared'))->releaseAfter(30)->expireAfter(300)],
            'overlap_drop' => [(new WithoutOverlapping('shared'))->dontRelease()],
            'throttle' => [new ThrottlesExceptions(1, $decay)],
            'throttle_delete' => [(new ThrottlesExceptions(1, $decay))->deleteWhen(RuntimeException::class)],
            'throttle_redis' => [(new ThrottlesExceptionsWithRedis(1, $decay))->by('upstream')],
        };
    }

    public function handle()
    {
        static::$ran++;

        static::$locksWhileRunning = app(LockIndex::class)->inspect();

        if ($this->throws) {
            throw new RuntimeException('Upstream failed');
        }
    }
}
