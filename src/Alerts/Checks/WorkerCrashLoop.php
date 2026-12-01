<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\RestartReasons;

class WorkerCrashLoop extends CountsRestarts
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'worker_crash_loop';
    }

    /**
     * Get the severity of the check's alerts when the configuration does not set one.
     *
     * @return string
     */
    public function defaultSeverity()
    {
        return 'critical';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['threshold' => 5, 'window' => 300];
    }

    /**
     * Get the restart reason the check counts.
     *
     * @return string
     */
    protected function reason()
    {
        return RestartReasons::CRASHED;
    }

    /**
     * Fire for each supervisor whose workers crashed too often over the window.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $window = (int) $this->setting('window', 300);
        $threshold = max(1, (int) $this->setting('threshold', 5));

        return collect($this->restarts($window))
            ->filter(fn ($restarts) => $restarts >= $threshold)
            ->map(fn ($restarts, $supervisor) => $this->alert(
                $supervisor, "Workers of {$supervisor} keep crashing",
                "{$restarts} workers of supervisor [{$supervisor}] exited without a reason and were restarted in the last {$this->seconds($window)}, such as after a fatal error or being killed. Check the supervisor's output and your error tracker.",
                ['supervisor' => $supervisor, 'restarts' => $restarts, 'window' => $window],
                $this->dashboardUrl('metrics/insights')
            ))
            ->values()
            ->all();
    }
}
