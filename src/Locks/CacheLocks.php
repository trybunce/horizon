<?php

namespace Laravel\Horizon\Locks;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;

class CacheLocks
{
    /**
     * Get the cache repository of the given store, or the default store.
     *
     * @param  string|null  $store
     * @return \Illuminate\Contracts\Cache\Repository
     */
    public static function store($store = null)
    {
        return Container::getInstance()->make(CacheFactory::class)->store($store);
    }

    /**
     * Determine if the given store is the default cache store.
     *
     * @param  string|null  $store
     * @return bool
     */
    public static function isDefaultStore($store)
    {
        return $store === null || $store === config('cache.default');
    }

    /**
     * Get a short hash of the given lock key, to refer to the lock without writing its key.
     *
     * @param  string|null  $key
     * @return string|null
     */
    public static function hash($key)
    {
        return is_string($key) ? substr(hash('sha256', $key), 0, 12) : null;
    }

    /**
     * Get the owner currently holding the given lock, or null if nobody holds it.
     *
     * @param  \Illuminate\Contracts\Cache\Repository  $cache
     * @param  string  $key
     * @return string|null
     */
    public static function owner(Repository $cache, $key)
    {
        $lock = $cache->lock($key);

        // Every lock driver can read its owner, but the method is protected before Laravel 13.7...
        $owner = (fn () => $this->getCurrentOwner())->call($lock);

        return is_string($owner) && $owner !== '' ? $owner : null;
    }

    /**
     * Release the given lock, but only if the given owner still holds it.
     *
     * @param  \Illuminate\Contracts\Cache\Repository  $cache
     * @param  string  $key
     * @param  string  $owner
     * @return bool
     */
    public static function release(Repository $cache, $key, $owner)
    {
        return (bool) $cache->restoreLock($key, $owner)->release();
    }
}
