<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Contracts\InsightsRepository;

abstract class CountsRestarts extends Check
{
    /**
     * Get the restart reason the check counts.
     *
     * @return string
     */
    abstract protected function reason();

    /**
     * Get why the check can not run, if it can not.
     *
     * @return string|null
     */
    public function unavailable()
    {
        if (! config('horizon.insights.enabled', false)) {
            return 'Insights are off (horizon.insights.enabled), so the reasons workers restart are not recorded.';
        }

        return method_exists(app(InsightsRepository::class), 'restartTotals')
            ? null
            : 'The insights repository does not keep the running totals of worker restarts.';
    }

    /**
     * Get how many workers of each running supervisor restarted for the check's reason over the window.
     *
     * @param  int  $window
     * @return array<string, int>
     */
    protected function restarts($window)
    {
        $supervisors = array_map(fn ($supervisor) => (string) $supervisor->name, $this->fleet()->supervisors());

        $totals = array_fill_keys($supervisors, 0);

        foreach (app(InsightsRepository::class)->restartTotals($supervisors) as $supervisor => $restarts) {
            foreach ($restarts as $restart) {
                if ($restart['reason'] === $this->reason()) {
                    $totals[$supervisor] = ($totals[$supervisor] ?? 0) + $restart['count'];
                }
            }
        }

        return array_map(
            fn ($growth) => (int) $growth,
            $this->counters()->growth($this->slug(), $totals, $window, $this->now())
        );
    }
}
