<?php

namespace Laravel\Horizon\Contracts;

interface InsightsRepository
{
    /**
     * Record a sample of a supervisor and its workers in the current trend bucket.
     *
     * @param  string  $supervisor
     * @param  array{memory: int, limit: int|null, host: string, worker_memory: int|null, worker_cpu: float|null, wall: float|null, workers: array<string, int>}  $sample
     * @return void
     */
    public function recordSupervisorSample($supervisor, array $sample);

    /**
     * Record a sample of a master supervisor in the current trend bucket.
     *
     * @param  string  $master
     * @param  array{memory: int, limit: int|null, host: string}  $sample
     * @return void
     */
    public function recordMasterSample($master, array $sample);

    /**
     * Get the average memory and cores used by the workers of the fleet and each supervisor.
     *
     * @return array{labels: array<int, int>, memory: array<int, int|null>, cpu: array<int, float|null>, supervisors: object}
     */
    public function workerResources();

    /**
     * Get the peak memory of each supervisor and master and the average workers per queue.
     *
     * @return array{labels: array<int, int>, supervisors: array, masters: array, workers: object}
     */
    public function supervisorInsights();

    /**
     * Keep why the worker process with the given ID is stopping, for its supervisor to read.
     *
     * @param  int  $pid
     * @param  array{status: int, reason: string|null, memory: int|null, jobs: int|null}  $report
     * @return void
     */
    public function reportWorkerStop($pid, array $report);

    /**
     * Get and forget why the worker process with the given ID stopped, if it reported it.
     *
     * @param  int  $pid
     * @return array{status: int, reason: string|null, memory: int|null, jobs: int|null}|null
     */
    public function pullWorkerStop($pid);

    /**
     * Record a worker of the given supervisor and queue that was restarted for the given reason.
     *
     * @param  string  $supervisor
     * @param  string  $queue
     * @param  string  $reason
     * @param  int|null  $memory
     * @param  int|null  $jobs
     * @return void
     */
    public function recordRestart($supervisor, $queue, $reason, $memory = null, $jobs = null);

    /**
     * Get the number of worker restarts for each reason.
     *
     * @return array{labels: array<int, int>, reasons: object}
     */
    public function restarts();

    /**
     * Get the number of worker restarts of each supervisor, with totals per supervisor and queue.
     *
     * @return array{labels: array<int, int>, supervisors: object, groups: array}
     */
    public function restartsBySupervisor();
}
