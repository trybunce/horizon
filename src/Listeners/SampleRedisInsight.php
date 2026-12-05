<?php

namespace Laravel\Horizon\Listeners;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Lock;
use Laravel\Horizon\RedisInsight\Sampler;
use Throwable;

class SampleRedisInsight
{
    /**
     * The most seconds a master waits before it tries to take the fleet's sample again.
     *
     * @var int
     */
    const RETRY_AFTER = 60;

    /**
     * The time this master last tried to take a sample.
     *
     * @var int|null
     */
    public $lastAttempt;

    /**
     * Sample the Redis servers Horizon uses, once per interval across all masters.
     *
     * Each master tries at most once a minute, or once per interval when it is shorter, and
     * only the master that takes the lock samples. Nothing of the sample is ever thrown.
     *
     * @param  \Laravel\Horizon\Events\MasterSupervisorLooped  $event
     * @return void
     */
    public function handle(MasterSupervisorLooped $event)
    {
        if (! Sampler::enabled()) {
            return;
        }

        $now = CarbonImmutable::now()->getTimestamp();

        if (! is_null($this->lastAttempt) && $now - $this->lastAttempt < min(Sampler::interval(), static::RETRY_AFTER)) {
            return;
        }

        $this->lastAttempt = $now;

        try {
            if (app(Lock::class)->get('redis_insight:sampling', Sampler::interval())) {
                app(Sampler::class)->sample();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
