<?php

namespace Laravel\Horizon\Locks;

use Closure;

/**
 * @mixin \Illuminate\Contracts\Cache\Lock
 */
class SkipTrackingLock
{
    /**
     * The wrapped lock.
     *
     * @var \Illuminate\Contracts\Cache\Lock
     */
    public $lock;

    /**
     * The callback run when the lock can not be acquired.
     *
     * @var \Closure
     */
    public $whenRefused;

    /**
     * Create a new skip tracking lock instance.
     *
     * @param  \Illuminate\Contracts\Cache\Lock  $lock
     * @param  \Closure  $whenRefused
     * @return void
     */
    public function __construct($lock, Closure $whenRefused)
    {
        $this->lock = $lock;
        $this->whenRefused = $whenRefused;
    }

    /**
     * Attempt to acquire the lock.
     *
     * @param  callable|null  $callback
     * @return mixed
     */
    public function get($callback = null)
    {
        $result = $this->lock->get($callback);

        if ($result === false) {
            call_user_func($this->whenRefused);
        }

        return $result;
    }

    /**
     * Pass any other call to the wrapped lock.
     *
     * @param  string  $method
     * @param  array  $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        return $this->lock->{$method}(...$parameters);
    }
}
