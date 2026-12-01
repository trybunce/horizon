<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Queue\Events\JobDebounced;
use Illuminate\Queue\Jobs\RedisJob;
use Laravel\Horizon\JobLogger;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Locks\DebouncedJobs;
use Laravel\Horizon\Locks\LockStats;

class RecordDebouncedJob
{
    /**
     * The lock statistics instance.
     *
     * @var \Laravel\Horizon\Locks\LockStats
     */
    public $stats;

    /**
     * The job logger instance.
     *
     * @var \Laravel\Horizon\JobLogger
     */
    public $logger;

    /**
     * The debounced jobs of the current worker.
     *
     * @var \Laravel\Horizon\Locks\DebouncedJobs
     */
    public $debounced;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Locks\LockStats  $stats
     * @param  \Laravel\Horizon\JobLogger  $logger
     * @param  \Laravel\Horizon\Locks\DebouncedJobs  $debounced
     * @return void
     */
    public function __construct(LockStats $stats, JobLogger $logger, DebouncedJobs $debounced)
    {
        $this->stats = $stats;
        $this->logger = $logger;
        $this->debounced = $debounced;
    }

    /**
     * Record a debounced job that was superseded by a newer dispatch.
     *
     * @param  \Illuminate\Queue\Events\JobDebounced  $event
     * @return void
     */
    public function handle(JobDebounced $event)
    {
        $command = $event->command;

        $name = method_exists($command, 'displayName') ? $command->displayName() : get_class($command);

        $this->stats->recordDebounce($name, 'superseded');

        if (! $event->job instanceof RedisJob) {
            return;
        }

        $this->debounced->mark($event->job);

        $this->logger->job(
            'info', 'job.debounced', new JobPayload($event->job->getReservedJob()), $event->connectionName, $event->job->getQueue(),
            'was superseded by a newer dispatch and was deleted without running'
        );
    }
}
