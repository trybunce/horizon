<?php

namespace Laravel\Horizon\Listeners;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Alerts\AlertManager;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Events\MasterSupervisorDeployed;

class StartAlertQuietWindow
{
    /**
     * Hold alert notifications back for a while after Horizon was deployed.
     *
     * The checks and their timers keep running, so what still fires when the window ends is sent then.
     *
     * @param  \Laravel\Horizon\Events\MasterSupervisorDeployed  $event
     * @return void
     */
    public function handle(MasterSupervisorDeployed $event)
    {
        $seconds = (int) config('horizon.alerts.suppress_after_deploy', 300);

        if (! AlertManager::enabled() || $seconds <= 0) {
            return;
        }

        $now = CarbonImmutable::now()->getTimestamp();

        app(AlertRepository::class)->startQuietWindow(
            $now, $now + $seconds, "Horizon was deployed on [{$event->master}]", null, extendOnly: true
        );
    }
}
