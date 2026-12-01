<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Queue\Events\UniqueJobSkipped;
use Illuminate\Support\Carbon;
use Laravel\Horizon\JobLogger;
use Laravel\Horizon\Locks\CacheLocks;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\LockStats;
use Laravel\Horizon\Locks\UniqueLockDetails;
use Throwable;

class RecordSkippedDispatch
{
    /**
     * The lock statistics instance.
     *
     * @var \Laravel\Horizon\Locks\LockStats
     */
    public $stats;

    /**
     * The lock index instance.
     *
     * @var \Laravel\Horizon\Locks\LockIndex
     */
    public $index;

    /**
     * The job logger instance.
     *
     * @var \Laravel\Horizon\JobLogger
     */
    public $logger;

    /**
     * The unique lock details instance.
     *
     * @var \Laravel\Horizon\Locks\UniqueLockDetails
     */
    public $details;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Locks\LockStats  $stats
     * @param  \Laravel\Horizon\Locks\LockIndex  $index
     * @param  \Laravel\Horizon\JobLogger  $logger
     * @param  \Laravel\Horizon\Locks\UniqueLockDetails  $details
     * @return void
     */
    public function __construct(LockStats $stats, LockIndex $index, JobLogger $logger, UniqueLockDetails $details)
    {
        $this->stats = $stats;
        $this->index = $index;
        $this->logger = $logger;
        $this->details = $details;
    }

    /**
     * Handle the event.
     *
     * @param  \Illuminate\Queue\Events\UniqueJobSkipped  $event
     * @return void
     */
    public function handle(UniqueJobSkipped $event)
    {
        $this->record($event->job);
    }

    /**
     * Record a dispatch of the given job that was skipped because its unique lock was held.
     *
     * @param  mixed  $job
     * @return void
     */
    public function record($job)
    {
        try {
            $lock = $this->details->describe($job);

            $name = method_exists($job, 'displayName') ? $job->displayName() : get_class($job);

            $hash = CacheLocks::hash($lock['key']);

            $this->stats->recordSkipped($name, UniqueLockDetails::displayId($lock), $hash);

            $holder = rescue(fn () => $this->index->find($lock['key']), report: false);

            $this->logger->log(
                'warning', "Dispatch of {$name} was discarded because its unique lock [lock:{$hash}] is held".
                    (isset($holder['job_id']) ? " by [job:{$holder['job_id']}]" : ''), [
                        'event' => 'unique_lock.discarded',
                        'job' => $name,
                        'lock_hash' => $hash,
                        'held_by_job_id' => $holder['job_id'] ?? null,
                        'held_for_seconds' => isset($holder['held_since']) ? Carbon::now()->getTimestamp() - $holder['held_since'] : null,
                    ]
            );
        } catch (Throwable) {
            //
        }
    }
}
