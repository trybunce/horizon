<?php

namespace Laravel\Horizon\Listeners;

use Laravel\Horizon\Events\JobDeleted;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobsMoved;
use Laravel\Horizon\Locks\CacheLocks;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\UniqueLockDetails;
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
     * The unique lock details instance.
     *
     * @var \Laravel\Horizon\Locks\UniqueLockDetails
     */
    public $details;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Locks\LockIndex  $index
     * @param  \Laravel\Horizon\Locks\UniqueLockDetails  $details
     * @return void
     */
    public function __construct(LockIndex $index, UniqueLockDetails $details)
    {
        $this->index = $index;
        $this->details = $details;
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
        if (! $lock = $this->lockOf($event->payload->decoded)) {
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
     * Point the index entries of the unique locks held by moved jobs at the queue the jobs were moved to.
     *
     * @param  \Laravel\Horizon\Events\JobsMoved  $event
     * @return void
     */
    public function moved(JobsMoved $event)
    {
        foreach ($event->payloads as $payload) {
            if (! is_array($payload->decoded) || ! $lock = $this->lockOf($payload->decoded)) {
                continue;
            }

            $entry = rescue(fn () => $this->index->find($lock['key']), report: false);

            if (is_array($entry) && ($entry['job_id'] ?? null) === $payload->id()) {
                $this->index->put(array_merge($entry, ['connection' => $event->toConnection, 'queue' => $event->to]));
            }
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
        if (! isset($payload['uniqueLock']) || ! $this->index->enabled()) {
            return null;
        }

        $lock = rescue(fn () => $this->details->fromPayload($payload), report: false);

        return is_array($lock) && is_string($lock['owner'] ?? null) ? $lock : null;
    }
}
