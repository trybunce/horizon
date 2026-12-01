<?php

namespace Laravel\Horizon\Locks;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;

trait TracksSkippedDispatches
{
    /**
     * Get the cache store the unique lock of the job is held in.
     *
     * Before Laravel 13.25, Laravel does not report a dispatch it skips because the lock is held.
     * On those versions, the default store is wrapped so Horizon sees the lock being refused.
     *
     * @return \Illuminate\Contracts\Cache\Repository|\Laravel\Horizon\Locks\SkipTrackingCache
     */
    public function uniqueVia()
    {
        $cache = Container::getInstance()->make(Cache::class);

        return class_exists('Illuminate\Queue\Events\UniqueJobSkipped')
            ? $cache
            : new SkipTrackingCache($cache, $this);
    }
}
