<?php

namespace Laravel\Horizon;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Laravel\Horizon\Contracts\JobRepository;
use Throwable;

class JobRescheduler
{
    /**
     * The job was rescheduled.
     *
     * @var string
     */
    const RESCHEDULED = 'rescheduled';

    /**
     * The job was moved onto its queue to run right away, since its new time has passed.
     *
     * @var string
     */
    const PERFORMED = 'performed';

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
     * The job logger instance.
     *
     * @var \Laravel\Horizon\JobLogger
     */
    public $logger;

    /**
     * Create a new job rescheduler instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @param  \Laravel\Horizon\JobLogger  $logger
     * @return void
     */
    public function __construct(JobRepository $jobs, QueueFactory $queues, JobLogger $logger)
    {
        $this->jobs = $jobs;
        $this->queues = $queues;
        $this->logger = $logger;
    }

    /**
     * Change the time the given delayed job becomes available, running it right away when the time has passed.
     *
     * The "origin" and "user" options tell who rescheduled the job, for the log.
     *
     * @param  string  $id
     * @param  int  $availableAt
     * @param  array{origin?: string|null, user?: mixed}  $options
     * @return string  One of the outcome constants
     */
    public function reschedule($id, $availableAt, array $options = [])
    {
        if (is_null($job = $this->jobs->getJobs([$id])->first())) {
            return static::MISSING;
        }

        $outcome = $this->attempt($job, (int) $availableAt);

        if ($outcome === static::RESCHEDULED) {
            $this->log($job, (int) $availableAt, 'was rescheduled to run at '.CarbonImmutable::createFromTimestamp((int) $availableAt)->toIso8601String(), $options);
        } elseif ($outcome === static::PERFORMED) {
            $this->log($job, CarbonImmutable::now()->getTimestamp(), 'was rescheduled to run now', $options);
        }

        return $outcome;
    }

    /**
     * Get the UNIX timestamp of the given ISO 8601 date and time, or of the given number of seconds.
     *
     * A number of seconds is a UNIX timestamp, or a delay counted from now when relative.
     *
     * @param  mixed  $value
     * @param  bool  $relative
     * @return int|null
     */
    public static function timestamp($value, $relative = false)
    {
        if (is_int($value) || (is_string($value) && preg_match('/^\d{1,11}$/', $value))) {
            return $relative ? CarbonImmutable::now()->getTimestamp() + (int) $value : (int) $value;
        }

        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}(:?\d{2})?)?$/i', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Try to change the time the given delayed job becomes available.
     *
     * @param  object  $job
     * @param  int  $availableAt
     * @return string
     */
    protected function attempt($job, $availableAt)
    {
        if ($job->status !== 'pending' || (int) $job->delay < 1 ||
            (config('queue.connections')[$job->connection]['driver'] ?? null) !== 'redis' ||
            ! ($queue = $this->queues->connection($job->connection)) instanceof RedisQueue) {
            return static::NOT_DELAYED;
        }

        if ($availableAt <= CarbonImmutable::now()->getTimestamp()) {
            return $this->performNow($queue, $job);
        }

        if (! $queue->reschedule($job->queue, $job->payload, $availableAt)) {
            return static::NO_LONGER_DELAYED;
        }

        if (method_exists($this->jobs, 'rescheduled')) {
            $this->jobs->rescheduled($job->id, $availableAt);
        }

        return static::RESCHEDULED;
    }

    /**
     * Log the given rescheduled job with who rescheduled it.
     *
     * @param  object  $job
     * @param  int  $availableAt
     * @param  string  $message
     * @param  array  $options
     * @return void
     */
    protected function log($job, $availableAt, $message, array $options)
    {
        $this->logger->job(
            'info', 'job.rescheduled', new JobPayload($job->payload), $job->connection, $job->queue, $message,
            [
                'previous_available_at' => is_numeric($job->available_at) ? (int) $job->available_at : null,
                'available_at' => $availableAt,
                'origin' => $options['origin'] ?? null,
                'user' => $options['user'] ?? null,
            ]
        );
    }

    /**
     * Move the given delayed job onto its queue so it runs right away.
     *
     * @param  \Laravel\Horizon\RedisQueue  $queue
     * @param  object  $job
     * @return string
     */
    protected function performNow(RedisQueue $queue, $job)
    {
        if (! $queue->performNow($job->queue, $job->payload)) {
            return static::NO_LONGER_DELAYED;
        }

        $this->jobs->migrated($job->connection, $job->queue, collect([new JobPayload($job->payload)]));

        return static::PERFORMED;
    }
}
