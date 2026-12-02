<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\ProvisioningPlan;

class Misconfiguration extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'misconfiguration';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['cooldown' => 86400];
    }

    /**
     * Fire for each supervisor whose timeout is not below its connection's "retry_after".
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $environment = $this->fleet()->environment();

        return collect(ProvisioningPlan::get(MasterSupervisor::name())->timeoutMismatches((string) $environment))
            ->map(fn ($mismatch) => $this->alert(
                'timeout:'.$mismatch['supervisor'], "Supervisor {$mismatch['supervisor']} may run jobs twice",
                "Supervisor [{$mismatch['supervisor']}] has a timeout of {$mismatch['timeout']}s, which is not below the retry_after of {$mismatch['retry_after']}s on the [{$mismatch['connection']}] connection. A job that runs longer than retry_after is handed to a second worker while it still runs.",
                $mismatch + ['environment' => $environment]
            ))
            ->all();
    }
}
