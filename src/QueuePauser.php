<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Queue\Worker;

class QueuePauser
{
    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory|\Illuminate\Queue\QueueManager
     */
    public $queue;

    /**
     * Create a new queue pauser instance.
     *
     * @param  \Illuminate\Contracts\Queue\Factory  $queue
     * @return void
     */
    public function __construct(QueueFactory $queue)
    {
        $this->queue = $queue;
    }

    /**
     * Determine if single queues can be paused in this environment.
     *
     * Requires Laravel 12.40+ and a default cache store that is shared with the workers.
     *
     * @return bool
     */
    public function supported()
    {
        return method_exists($this->queue, 'pause')
            && method_exists($this->queue, 'resume')
            && method_exists($this->queue, 'isPaused')
            && (! property_exists(Worker::class, 'pausable') || Worker::$pausable)
            && ! in_array($this->cacheDriver(), ['array', 'null'], true);
    }

    /**
     * Determine if all queues can be paused at once in this environment.
     *
     * Requires Laravel 13.25+ in addition to single queue pausing support.
     *
     * @return bool
     */
    public function supportsPausingAll()
    {
        return $this->supported()
            && method_exists($this->queue, 'pauseAll')
            && method_exists($this->queue, 'resumeAll');
    }

    /**
     * Pause the given queue, or every queue of a comma-joined group.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return void
     */
    public function pause($connection, $queue)
    {
        if (! $this->supported()) {
            return;
        }

        foreach (explode(',', $queue) as $name) {
            $this->queue->pause($connection, $name);
        }
    }

    /**
     * Resume the given queue, or every queue of a comma-joined group.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return void
     */
    public function resume($connection, $queue)
    {
        if (! $this->supported()) {
            return;
        }

        foreach (explode(',', $queue) as $name) {
            $this->queue->resume($connection, $name);
        }
    }

    /**
     * Determine if the given queue, or every queue of a comma-joined group, is paused.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return bool
     */
    public function isPaused($connection, $queue)
    {
        if (! $this->supported()) {
            return false;
        }

        foreach (explode(',', $queue) as $name) {
            if (! $this->queue->isPaused($connection, $name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if all queues have been paused at once.
     *
     * @return bool
     */
    public function allPaused()
    {
        if (! $this->supportsPausingAll()) {
            return false;
        }

        // The framework has no getter for the "pause all" flag, but while the flag is set every
        // queue is reported as paused, including this nameless one that can't be paused alone...
        return $this->queue->isPaused('', '');
    }

    /**
     * Lift the pause of all queues, keeping single queues that were paused on their own.
     *
     * @return void
     */
    public function resumeAll()
    {
        if ($this->supportsPausingAll()) {
            $this->queue->resumeAll();
        }
    }

    /**
     * Get the driver of the default cache store.
     *
     * @return string|null
     */
    protected function cacheDriver()
    {
        $store = config('cache.default');

        return config("cache.stores.{$store}.driver");
    }
}
