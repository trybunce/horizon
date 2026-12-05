<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Laravel\Horizon\Contracts\JobRepository;

class JobRescheduler
{
    /**
     * The job was rescheduled.
     *
     * @var string
     */
    const RESCHEDULED = 'rescheduled';

    /**
     * The job could not be found.
     *
     * @var string
     */
    const MISSING = 'missing';

    /**
     * The job is not a delayed job on a Redis connection.
     *
     * @var string
     */
    const NOT_DELAYED = 'not_delayed';

    /**
     * The job is no longer delayed on its queue.
     *
     * @var string
     */
    const NO_LONGER_DELAYED = 'no_longer_delayed';

    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queues;

    /**
     * Create a new job rescheduler instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @return void
     */
    public function __construct(JobRepository $jobs, QueueFactory $queues)
    {
        $this->jobs = $jobs;
        $this->queues = $queues;
    }

    /**
     * Change the time the given delayed job becomes available.
     *
     * @param  string  $id
     * @param  int  $availableAt
     * @return string  One of the outcome constants
     */
    public function reschedule($id, $availableAt)
    {
        if (is_null($job = $this->jobs->getJobs([$id])->first())) {
            return static::MISSING;
        }

        if ($job->status !== 'pending' || (int) $job->delay < 1 ||
            (config('queue.connections')[$job->connection]['driver'] ?? null) !== 'redis' ||
            ! ($queue = $this->queues->connection($job->connection)) instanceof RedisQueue) {
            return static::NOT_DELAYED;
        }

        if (! $queue->reschedule($job->queue, $job->payload, $availableAt)) {
            return static::NO_LONGER_DELAYED;
        }

        if (method_exists($this->jobs, 'rescheduled')) {
            $this->jobs->rescheduled($id, $availableAt);
        }

        return static::RESCHEDULED;
    }
}
