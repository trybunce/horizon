<?php

namespace Laravel\Horizon;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Collection;
use Throwable;

class StaleReservedJobs
{
    /**
     * The number of seconds past the "retry_after" time of its connection after which a job in progress is stale.
     *
     * @var int
     */
    public $margin = 60;

    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queues;

    /**
     * Create a new instance.
     *
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @return void
     */
    public function __construct(QueueFactory $queues)
    {
        $this->queues = $queues;
    }

    /**
     * Mark each of the given jobs in progress as stale or not.
     *
     * A job is stale when its queue no longer holds it as reserved, as when its worker died and the
     * reservation expired, or when it has been reserved for longer than its connection allows.
     *
     * @param  iterable<int, object>  $jobs
     * @return \Illuminate\Support\Collection<int, object>
     */
    public function mark($jobs)
    {
        $jobs = collect($jobs)->values();

        $queues = $jobs->pluck('connection')->unique()->mapWithKeys(
            fn ($connection) => [(string) $connection => $this->queue((string) $connection)]
        );

        $held = $this->heldByTheirQueues($jobs, $queues);

        foreach ($jobs as $index => $job) {
            $job->stale = ($held[$index] ?? null) === false
                || $this->reservedTooLong($job, $queues[(string) $job->connection] ?? null);
        }

        return $jobs;
    }

    /**
     * Determine if the given job in progress is stale.
     *
     * @param  object  $job
     * @return bool
     */
    public function isStale($job)
    {
        return $this->mark([clone $job])->first()->stale;
    }

    /**
     * Determine for each of the given jobs if its queue still holds it as reserved, keyed by the job's index.
     *
     * Jobs on connections that are not Horizon Redis queues can not be checked and are left out.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $jobs
     * @param  \Illuminate\Support\Collection<string, \Laravel\Horizon\RedisQueue|null>  $queues
     * @return array<int, bool>
     */
    protected function heldByTheirQueues(Collection $jobs, Collection $queues)
    {
        $held = [];

        foreach ($jobs->groupBy(fn ($job) => (string) $job->connection, true) as $connection => $group) {
            if (! ($queue = $queues[$connection] ?? null)) {
                continue;
            }

            $results = $queue->holdsReserved($group->map(fn ($job) => [
                $job->queue, $job->payload, $job->id,
            ])->values()->all());

            foreach ($group->keys()->values() as $position => $index) {
                $held[$index] = $results[$position] ?? true;
            }
        }

        return $held;
    }

    /**
     * Determine if the given job has been reserved for longer than its connection allows.
     *
     * @param  object  $job
     * @param  \Laravel\Horizon\RedisQueue|null  $queue
     * @return bool
     */
    protected function reservedTooLong($job, $queue)
    {
        $retryAfter = $queue
            ? $queue->retryAfter()
            : config('queue.connections.'.$job->connection.'.retry_after');

        if (! is_numeric($retryAfter) || ! is_numeric($job->reserved_at ?? null)) {
            return false;
        }

        return (float) $job->reserved_at + (int) $retryAfter + $this->margin < CarbonImmutable::now()->getTimestamp();
    }

    /**
     * Get the Horizon Redis queue of the given connection, if it is one.
     *
     * @param  string  $connection
     * @return \Laravel\Horizon\RedisQueue|null
     */
    protected function queue($connection)
    {
        if ($connection === '' || config('queue.connections.'.$connection.'.driver') !== 'redis') {
            return null;
        }

        try {
            $queue = $this->queues->connection($connection);
        } catch (Throwable) {
            return null;
        }

        return $queue instanceof RedisQueue ? $queue : null;
    }
}
