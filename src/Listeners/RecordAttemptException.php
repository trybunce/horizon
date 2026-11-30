<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Jobs\RedisJob;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\ReleaseReasons;

class RecordAttemptException
{
    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * The release reasons of the current worker.
     *
     * @var \Laravel\Horizon\ReleaseReasons
     */
    public $reasons;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Laravel\Horizon\ReleaseReasons  $reasons
     * @return void
     */
    public function __construct(JobRepository $jobs, ReleaseReasons $reasons)
    {
        $this->jobs = $jobs;
        $this->reasons = $reasons;
    }

    /**
     * Handle the event.
     *
     * @param  \Illuminate\Queue\Events\JobExceptionOccurred  $event
     * @return void
     */
    public function handle(JobExceptionOccurred $event)
    {
        if (! $event->job instanceof RedisJob || $event->job->hasFailed()) {
            return;
        }

        $id = (new JobPayload($event->job->getReservedJob()))->id();

        $this->reasons->set($id, 'exception');

        $limit = (int) config('horizon.attempt_exceptions', 1);

        if ($limit < 1 || ! method_exists($this->jobs, 'recordAttempt')) {
            return;
        }

        $this->jobs->recordAttempt($id, [
            'attempt' => $event->job->attempts(),
            'type' => 'exception',
            'class' => get_class($event->exception),
            'message' => $event->exception->getMessage(),
            'trace' => (string) $event->exception,
            'at' => str_replace(',', '.', microtime(true)),
        ], $limit);
    }
}
