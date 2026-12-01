<?php

namespace Laravel\Horizon\Alerts\Checks;

class MasterOutOfMemory extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'master_out_of_memory';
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
     * Fire for each master supervisor that ran out of memory during the window.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $window = (int) $this->setting('window', 600);

        return collect($this->events()->since($this->slug(), $window))
            ->groupBy('master')
            ->filter(fn ($events) => $events->count() >= max(1, (int) $this->setting('threshold', 1)))
            ->map(function ($events, $master) use ($window) {
                $last = $events->last();

                return $this->alert(
                    $master, "Horizon ran out of memory on {$master}",
                    "The master supervisor [{$master}] used {$last['memory']}MB, over horizon.memory_limit of {$last['limit']}, and terminated. This happened {$events->count()} time(s) in the last {$this->seconds($window)}. Your process monitor should start it again.",
                    ['master' => $master, 'memory' => $last['memory'], 'limit' => $last['limit'], 'times' => $events->count()],
                    $this->dashboardUrl('dashboard')
                );
            })
            ->values()
            ->all();
    }
}
