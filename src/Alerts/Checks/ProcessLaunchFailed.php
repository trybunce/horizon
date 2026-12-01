<?php

namespace Laravel\Horizon\Alerts\Checks;

class ProcessLaunchFailed extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'process_launch_failed';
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
        return ['threshold' => 1, 'window' => 600];
    }

    /**
     * Fire for each supervisor that could not launch a worker process during the window.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $window = (int) $this->setting('window', 600);

        return collect($this->events()->since($this->slug(), $window))
            ->groupBy('supervisor')
            ->filter(fn ($events) => $events->count() >= max(1, (int) $this->setting('threshold', 1)))
            ->map(function ($events, $supervisor) use ($window) {
                $last = $events->last();

                return $this->alert(
                    $supervisor, "Supervisor {$supervisor} can not launch workers",
                    "Supervisor [{$supervisor}] failed to launch a worker for [{$last['queue']}] {$events->count()} time(s) in the last {$this->seconds($window)}. Check the supervisor's output for the error.",
                    ['supervisor' => $supervisor, 'connection' => $last['connection'], 'queue' => $last['queue'], 'failures' => $events->count()],
                    $this->dashboardUrl('dashboard')
                );
            })
            ->values()
            ->all();
    }
}
