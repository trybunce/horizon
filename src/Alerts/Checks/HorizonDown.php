<?php

namespace Laravel\Horizon\Alerts\Checks;

class HorizonDown extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'horizon_down';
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
        return ['for' => 120];
    }

    /**
     * Determine if the check runs in the fleet, which can not notice that it is gone itself.
     *
     * @return bool
     */
    public function runsInFleet()
    {
        return false;
    }

    /**
     * Fire when no master supervisor reported in.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        if (! empty($this->fleet()->masters())) {
            return [];
        }

        return [$this->alert(
            'fleet', 'Horizon is not running',
            'No master supervisor has reported in, so no jobs are being processed. Check that horizon is running on your servers.',
            ['environment' => $this->fleet()->environment()],
            $this->dashboardUrl('dashboard')
        )];
    }
}
