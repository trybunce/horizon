<?php

namespace Laravel\Horizon\Repositories;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\CountsFailedJobsByQueue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\QueuePauser;
use Laravel\Horizon\WaitTimeCalculator;

class RedisWorkloadRepository implements WorkloadRepository
{
    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queue;

    /**
     * The wait time calculator instance.
     *
     * @var \Laravel\Horizon\WaitTimeCalculator
     */
    public $waitTime;

    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * The master supervisor repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\MasterSupervisorRepository
     */
    private $masters;

    /**
     * The supervisor repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\SupervisorRepository
     */
    private $supervisors;

    /**
     * Create a new repository instance.
     *
     * @param  \Illuminate\Contracts\Queue\Factory  $queue
     * @param  \Laravel\Horizon\WaitTimeCalculator  $waitTime
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @param  \Laravel\Horizon\Contracts\SupervisorRepository  $supervisors
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @return void
     */
    public function __construct(
        QueueFactory $queue,
        WaitTimeCalculator $waitTime,
        MasterSupervisorRepository $masters,
        SupervisorRepository $supervisors,
        JobRepository $jobs,
    ) {
        $this->jobs = $jobs;
        $this->queue = $queue;
        $this->masters = $masters;
        $this->waitTime = $waitTime;
        $this->supervisors = $supervisors;
    }

    /**
     * Get the current workload of each queue.
     *
     * @return array<int, array{"name": string, "connection": string, "length": int, "delayed": int, "failed": int|null, "wait": int, "actual_wait": float|null, "expected_wait": float|null, "processes": int, "paused": bool, "split_queues": null|array<int, array{"name": string, "length": int, "delayed": int, "failed": int|null, "wait": int, "actual_wait": float|null, "expected_wait": float|null, "paused": bool}>}>
     */
    public function get()
    {
        $processes = $this->processes();

        $pauser = app(QueuePauser::class);

        return collect($this->waitTime->calculate())
            ->map(function ($waitTime, $queue) use ($processes, $pauser) {
                [$connection, $queueName] = explode(':', $queue, 2);

                $totalProcesses = $processes[$queue] ?? 0;

                $length = ! Str::contains($queue, ',')
                    ? collect([$queueName => $this->queue->connection($connection)->readyNow($queueName)])
                    : collect(explode(',', $queueName))->mapWithKeys(function ($queueName) use ($connection) {
                        return [$queueName => $this->queue->connection($connection)->readyNow($queueName)];
                    });

                $waits = $length->map(fn ($length, $queueName) => [
                    'actual' => $this->waitTime->actualWaitFor($connection, $queueName),
                    'expected' => $this->waitTime->expectedWaitFor($queueName),
                ]);

                $delayed = $length->map(fn ($length, $queueName) => $this->queue->connection($connection)->delayedCount($queueName));

                $failed = $length->map(fn ($length, $queueName) => $this->countFailed($connection, $queueName));

                $splitQueues = Str::contains($queue, ',') ? $length->map(function ($length, $queueName) use ($connection, $totalProcesses, $waits, $delayed, $failed, &$wait, $pauser) {
                    return [
                        'name' => $queueName,
                        'length' => $length,
                        'delayed' => $delayed[$queueName],
                        'failed' => $failed[$queueName],
                        'wait' => $wait += $this->waitTime->calculateTimeToClear($connection, $queueName, $totalProcesses),
                        'actual_wait' => $waits[$queueName]['actual'],
                        'expected_wait' => $waits[$queueName]['expected'],
                        'paused' => $pauser->isPaused($connection, $queueName),
                    ];
                }) : null;

                return [
                    'name' => $queueName,
                    'connection' => $connection,
                    'length' => $length->sum(),
                    'delayed' => $delayed->sum(),
                    'failed' => $failed->containsStrict(null) ? null : $failed->sum(),
                    'wait' => $waitTime,
                    'actual_wait' => $waits->pluck('actual')->reject(fn ($wait) => is_null($wait))->max(),
                    'expected_wait' => $waits->pluck('expected')->reject(fn ($wait) => is_null($wait))->max(),
                    'processes' => $totalProcesses,
                    'paused' => $pauser->isPaused($connection, $queueName),
                    'split_queues' => $splitQueues,
                ];
            })
            ->values()
            ->toArray();
    }

    /**
     * Get the number of failed jobs for the given queue, if the job repository can count them.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return int|null
     */
    private function countFailed($connection, $queue)
    {
        return $this->jobs instanceof CountsFailedJobsByQueue
            ? $this->jobs->countFailedForQueue($connection, $queue)
            : null;
    }

    /**
     * Get the number of processes of each queue.
     *
     * @return array
     */
    private function processes()
    {
        return collect($this->supervisors->all())
            ->pluck('processes')
            ->reduce(function ($final, $queues) {
                foreach ($queues as $queue => $processes) {
                    $final[$queue] = isset($final[$queue]) ? $final[$queue] + $processes : $processes;
                }

                return $final;
            }, []);
    }
}
