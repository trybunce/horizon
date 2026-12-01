<?php

namespace Laravel\Horizon\Listeners;

use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Events\MasterSupervisorOutOfMemory;
use Laravel\Horizon\MemoryLimit;

class MonitorMasterSupervisorMemory
{
    /**
     * Handle the event.
     *
     * The limit may carry a unit, such as "512M" or "1G". A plain number is in megabytes.
     *
     * @param  \Laravel\Horizon\Events\MasterSupervisorLooped  $event
     * @return void
     */
    public function handle(MasterSupervisorLooped $event)
    {
        $master = $event->master;

        if (is_null($memoryLimit = MemoryLimit::toMegabytes(config('horizon.memory_limit', 64)))) {
            return;
        }

        if ($master->memoryUsage() > $memoryLimit) {
            event(new MasterSupervisorOutOfMemory($master));

            $master->output('error', 'Memory limit exceeded: Using '.ceil($master->memoryUsage()).'/'.$memoryLimit.'MB. Consider increasing horizon.memory_limit.');

            $master->terminate(12);
        }
    }
}
