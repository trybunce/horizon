<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\TimeoutExceededException;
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

        $this->reasons->set($this->jobId($event->job), 'exception');

        $this->record($event->job, [
            'type' => 'exception',
            'class' => get_class($event->exception),
            'message' => $event->exception->getMessage(),
            'trace' => (string) $event->exception,
        ]);
    }

    /**
     * Record an attempt that ran longer than its timeout.
     *
     * @param  \Illuminate\Queue\Events\JobTimedOut  $event
     * @return void
     */
    public function timedOut(JobTimedOut $event)
    {
        if (! $event->job instanceof RedisJob || $event->job->hasFailed()) {
            return;
        }

        $timeout = $event->timeout ?? null;

        $this->record($event->job, [
            'type' => 'timeout',
            'class' => TimeoutExceededException::class,
            'message' => $timeout === null ? 'Job timed out' : "Job timed out after {$timeout}s",
            'trace' => null,
        ]);
    }

    /**
     * Store the attempt on the job, keeping only the most recent ones.
     *
     * @param  \Illuminate\Queue\Jobs\RedisJob  $job
     * @param  array  $attempt
     * @return void
     */
    protected function record(RedisJob $job, array $attempt)
    {
        $limit = (int) config('horizon.attempt_exceptions', 1);

        if ($limit < 1 || ! method_exists($this->jobs, 'recordAttempt')) {
            return;
        }

        $this->jobs->recordAttempt($this->jobId($job), [
            'attempt' => $job->attempts(),
            ...$attempt,
            'at' => str_replace(',', '.', microtime(true)),
        ], $limit);
    }

    /**
     * Get the Horizon ID of the given job.
     *
     * @param  \Illuminate\Queue\Jobs\RedisJob  $job
     * @return string
     */
    protected function jobId(RedisJob $job)
    {
        return (new JobPayload($job->getReservedJob()))->id();
    }
}
