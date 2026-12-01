<?php

namespace Laravel\Horizon\Listeners;

use Laravel\Horizon\Events\JobDeleted;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Locks\CacheLocks;
use Laravel\Horizon\Locks\LockIndex;
use Throwable;

class TrackUniqueLocks
{
    /**
     * The lock index instance.
     *
     * @var \Laravel\Horizon\Locks\LockIndex
     */
    public $index;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Locks\LockIndex  $index
     * @return void
     */
    public function __construct(LockIndex $index)
    {
        $this->index = $index;
    }

    /**
     * Link the unique lock of a queued job to the job.
     *
     * @param  \Laravel\Horizon\Events\JobPending  $event
     * @return void
     */
    public function pending(JobPending $event)
    {
        if ($lock = $this->lockOf($event->payload->decoded)) {
            $this->index->putUnique(
                $lock, $event->payload->id(), $event->payload->displayName(),
                $event->connectionName, $event->queue, true
            );
        }
    }

    /**
     * Remove the unique lock of a finished job from the index once it was released.
     *
     * @param  \Laravel\Horizon\Events\JobDeleted  $event
     * @return void
     */
    public function deleted(JobDeleted $event)
    {
        if (! $this->index->enabled() || ! $lock = $this->lockOf($event->payload->decoded)) {
            return;
        }

        try {
            $holder = CacheLocks::owner(CacheLocks::store($lock['store'] ?? null), $lock['key']);
        } catch (Throwable) {
            return;
        }

        if ($holder !== $lock['owner']) {
            $this->index->forget($lock['key'], $lock['owner']);
        }
    }

    /**
     * Get the unique lock recorded on the given payload at dispatch.
     *
     * @param  array  $payload
     * @return array|null
     */
    protected function lockOf(array $payload)
    {
        $lock = $payload['uniqueLock'] ?? null;

        return is_array($lock) && is_string($lock['key'] ?? null) && is_string($lock['owner'] ?? null) ? $lock : null;
    }
}
