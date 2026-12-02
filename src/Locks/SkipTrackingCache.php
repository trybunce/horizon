<?php

namespace Laravel\Horizon\Locks;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository;
use Laravel\Horizon\Listeners\RecordSkippedDispatch;

/**
 * @mixin \Illuminate\Contracts\Cache\Repository
 */
class SkipTrackingCache
{
    /**
     * The wrapped cache repository.
     *
     * @var \Illuminate\Contracts\Cache\Repository
     */
    public $cache;

    /**
     * The unique job the lock belongs to.
     *
     * @var mixed
     */
    public $job;

    /**
     * Create a new skip tracking cache instance.
     *
     * @param  \Illuminate\Contracts\Cache\Repository  $cache
     * @param  mixed  $job
     * @return void
     */
    public function __construct(Repository $cache, $job)
    {
        $this->cache = $cache;
        $this->job = $job;
    }

    /**
     * Get a lock instance that records the dispatch as skipped when it can not be acquired.
     *
     * @param  string  $name
     * @param  int  $seconds
     * @param  string|null  $owner
     * @return \Laravel\Horizon\Locks\SkipTrackingLock
     */
    public function lock($name, $seconds = 0, $owner = null)
    {
        return new SkipTrackingLock($this->cache->lock($name, $seconds, $owner), function () {
            Container::getInstance()->make(RecordSkippedDispatch::class)->record($this->job);
        });
    }

    /**
     * Pass any other call to the wrapped cache repository.
     *
     * @param  string  $method
     * @param  array  $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        return $this->cache->{$method}(...$parameters);
    }
}
