<?php

namespace Laravel\Horizon\Alerts\Checks;

class SupervisorOutOfMemory extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'supervisor_out_of_memory';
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
     * Fire for each supervisor that ran out of memory during the window.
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
                    $supervisor, "Supervisor {$supervisor} ran out of memory",
                    "Supervisor [{$supervisor}] used {$last['memory']}MB, over its memory limit of {$last['limit']}, and was restarted. This happened {$events->count()} time(s) in the last {$this->seconds($window)}.",
                    ['supervisor' => $supervisor, 'memory' => $last['memory'], 'limit' => $last['limit'], 'times' => $events->count()],
                    $this->dashboardUrl('dashboard')
                );
            })
            ->values()
            ->all();
    }
}
