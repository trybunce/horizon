<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\RedisJob;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Exceptions\JobStoppedException;

class FailStoppedJob
{
    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @return void
     */
    public function __construct(JobRepository $jobs)
    {
        $this->jobs = $jobs;
    }

    /**
     * Handle the event.
     *
     * A stopped job comes back once Redis moves its reserved copy onto the queue
     * again, so it is always on a later attempt and is failed before it runs.
     *
     * @param  \Illuminate\Queue\Events\JobProcessing  $event
     * @return void
     */
    public function handle(JobProcessing $event)
    {
        if (! $event->job instanceof RedisJob || $event->job->attempts() < 2 ||
            ! method_exists($this->jobs, 'wasStopped') ||
            ! $this->jobs->wasStopped($event->job->getJobId())) {
            return;
        }

        $event->job->fail(new JobStoppedException('The job was stopped from the dashboard.'));
    }
}
