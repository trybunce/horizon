<?php

namespace Laravel\Horizon\Contracts;

interface TrendRepository
{
    /**
     * Sample the workload and wait of every queue, once per interval across all masters.
     *
     * @return bool
     */
    public function sample();

    /**
     * Count a failed job on the given queue in the current interval.
     *
     * @param  string  $queue
     * @return void
     */
    public function recordFailure($queue);

    /**
     * Get the trends of every queue over the retention period.
     *
     * @return array{labels: array<int, int>, workload: object, wait: object, failures: object}
     */
    public function get();
}
