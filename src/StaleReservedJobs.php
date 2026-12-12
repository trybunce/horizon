<?php

namespace Laravel\Horizon;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Collection;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\ListsJobsByState;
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
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * Create a new instance.
     *
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @return void
     */
    public function __construct(QueueFactory $queues, JobRepository $jobs)
    {
        $this->queues = $queues;
        $this->jobs = $jobs;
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
     * Find all of the stale jobs in progress.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public function find()
    {
        $stale = collect();

        if (! $this->jobs instanceof ListsJobsByState) {
            return $stale;
        }

        $afterIndex = -1;

        do {
            $page = $this->jobs->getReserved($afterIndex);

            $stale = $stale->merge($this->mark($page)->filter(fn ($job) => $job->stale));

            $afterIndex = $page->last()->index ?? null;
        } while ($page->count() >= 50 && ! is_null($afterIndex));

        return $stale->values();
    }

    /**
     * Remove the given stale jobs, or all stale jobs, from the jobs in progress and mark them as pending.
     *
     * Neither the queues nor the job payloads are changed, so a job Laravel still holds runs as usual.
     *
     * @param  \Illuminate\Support\Collection<int, object>|null  $jobs
     * @return int
     */
    public function clear(?Collection $jobs = null)
    {
        if (! method_exists($this->jobs, 'clearReserved')) {
            return 0;
        }

        $jobs ??= $this->find();

        return $jobs->isEmpty() ? 0 : $this->jobs->clearReserved($jobs);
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
