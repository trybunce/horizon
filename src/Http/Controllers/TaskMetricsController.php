<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;

class TaskMetricsController extends MetricsOverviewController
{
    /**
     * Get the metrics of every measured scheduled task and their snapshots combined.
     *
     * @return array
     */
    public function index()
    {
        return $this->show('tasks');
    }

    /**
     * Get the snapshots of the scheduled task with the given name.
     *
     * Task names are commands or descriptions, so the name is given in the query string.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Support\Collection
     */
    public function snapshots(Request $request)
    {
        return collect($this->snapshotsOf('tasks', (string) $request->query('name')))
            ->map(function ($record) {
                $record->runtime = $this->seconds($record->runtime ?? null);
                $record->throughput = (int) $record->throughput;
                $record->failed = (int) ($record->failed ?? 0);

                return $record;
            });
    }
}
