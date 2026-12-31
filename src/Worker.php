<?php

namespace Laravel\Horizon;

use Illuminate\Queue\Worker as BaseWorker;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Exceptions\WorkerLostException;
use Throwable;

class Worker extends BaseWorker
{
    /**
     * The number of workers that may die while they run a job without a limit on its tries, before it is failed.
     *
     * @var int
     */
    const MAX_LOST_WORKERS = 3;

    /**
     * The weight of each queue the worker serves.
     *
     * @var array<string, int>
     */
    protected $queueWeights = [];

    /**
     * The weighted draw that orders the queues on each poll.
     *
     * @var \Laravel\Horizon\WeightedQueueOrder|null
     */
    protected $queueOrder;

    /**
     * Create a new Horizon worker that shares the dependencies of the given worker.
     *
     * @param  \Illuminate\Queue\Worker  $worker
     * @return static
     */
    public static function fromWorker(BaseWorker $worker)
    {
        return new static(
            $worker->manager,
            $worker->events,
            $worker->exceptions,
            $worker->isDownForMaintenance,
            $worker->resetScope
        );
    }

    /**
     * Set the queue weights used to order the queues on each poll.
     *
     * @param  array<string, int>  $weights
     * @param  \Laravel\Horizon\WeightedQueueOrder|null  $order
     * @return $this
     */
    public function setQueueWeights(array $weights, ?WeightedQueueOrder $order = null)
    {
        $this->queueWeights = $weights;
        $this->queueOrder = $order ?? new WeightedQueueOrder;

        return $this;
    }

    /**
     * Get the next job from the queue connection.
     *
     * @param  \Illuminate\Contracts\Queue\Queue  $connection
     * @param  string  $queue
     * @return \Illuminate\Contracts\Queue\Job|null
     */
    #[\Override]
    protected function getNextJob($connection, $queue)
    {
        $queue = $this->orderQueues($queue);

        if (! $this->shouldBlockOnAllQueues($connection, $queue)) {
            return parent::getNextJob($connection, $queue);
        }

        // Check every queue without blocking first, so a job waiting on a later queue is not
        // delayed by blocking on an earlier one. Only when every queue is empty do we block
        // on all of them at once, and then check them all again once a job has been pushed.
        $scan = fn () => parent::getNextJob($connection, $queue);

        $job = $connection->scanWithoutBlocking($scan);

        if ($job || $this->shouldQuit || ! $this->waitForScannedQueues($connection)) {
            return $job;
        }

        return $connection->scanWithoutBlocking($scan);
    }

    /**
     * Determine if the worker should block on all of the given queues at once.
     *
     * @param  \Illuminate\Contracts\Queue\Queue  $connection
     * @param  string  $queue
     * @return bool
     */
    protected function shouldBlockOnAllQueues($connection, $queue)
    {
        return $connection instanceof RedisQueue
            && $connection->blocksWhileWaiting()
            && str_contains($queue, ',');
    }

    /**
     * Wait until a job is pushed onto any of the queues the connection just scanned.
     *
     * @param  \Laravel\Horizon\RedisQueue  $connection
     * @return bool
     */
    protected function waitForScannedQueues(RedisQueue $connection)
    {
        try {
            return $connection->waitForScannedQueues();
        } catch (Throwable $e) {
            // Handle the failure the same way the parent handles a failed pop...
            $this->exceptions->report($e);

            $this->stopWorkerIfLostConnection($e);

            $this->sleep(1);

            return false;
        }
    }

    /**
     * Mark the given job as failed if it has used up its tries, or has no limit on them and keeps losing its worker.
     *
     * @param  string  $connectionName
     * @param  \Illuminate\Contracts\Queue\Job  $job
     * @param  int  $maxTries
     * @return void
     *
     * @throws \Throwable
     */
    #[\Override]
    protected function markJobAsFailedIfAlreadyExceedsMaxAttempts($connectionName, $job, $maxTries)
    {
        parent::markJobAsFailedIfAlreadyExceedsMaxAttempts($connectionName, $job, $maxTries);

        // The tries of a job are ignored until its retry window has passed, so they are no limit then...
        $hasLimit = ! $job->retryUntil() && ($job->maxTries() ?? $maxTries) > 0;

        if ($hasLimit || $job->attempts() <= self::MAX_LOST_WORKERS) {
            return;
        }

        $lost = $this->lostWorkers($job);

        if ($lost < self::MAX_LOST_WORKERS) {
            return;
        }

        $this->failJob($job, $e = new WorkerLostException(
            "{$job->resolveName()} was not retried: {$lost} workers died while they ran it."
        ));

        throw $e;
    }

    /**
     * Get the number of workers that died while they ran the given job.
     *
     * @param  \Illuminate\Contracts\Queue\Job  $job
     * @return int
     */
    protected function lostWorkers($job)
    {
        $jobs = app(JobRepository::class);

        return method_exists($jobs, 'lostWorkers') ? $jobs->lostWorkers($job->uuid() ?? $job->getJobId()) : 0;
    }

    /**
     * Order the given comma separated queues for the next poll.
     *
     * @param  string  $queue
     * @return string
     */
    protected function orderQueues($queue)
    {
        if (empty($this->queueWeights)) {
            return $queue;
        }

        return implode(',', $this->queueOrder->draw(explode(',', $queue), $this->queueWeights));
    }
}
