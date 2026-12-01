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
}
