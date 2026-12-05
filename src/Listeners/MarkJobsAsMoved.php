<?php

namespace Laravel\Horizon\Listeners;

use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events\JobsMoved;

class MarkJobsAsMoved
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
     * @param  \Laravel\Horizon\Events\JobsMoved  $event
     * @return void
     */
    public function handle(JobsMoved $event)
    {
        if (method_exists($this->jobs, 'moved')) {
            $this->jobs->moved($event->toConnection, $event->to, $event->payloads);
        }
    }
}
