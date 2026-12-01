<?php

namespace Laravel\Horizon\Listeners;

use Laravel\Horizon\Events\SupervisorLooped;
use Laravel\Horizon\Events\SupervisorOutOfMemory;
use Laravel\Horizon\MemoryLimit;

class MonitorSupervisorMemory
{
    /**
     * Handle the event.
     *
     * The limit may carry a unit, such as "512M" or "1G". A plain number is in megabytes.
     *
     * @param  \Laravel\Horizon\Events\SupervisorLooped  $event
     * @return void
     */
    public function handle(SupervisorLooped $event)
    {
        $supervisor = $event->supervisor;

        if (is_null($limit = MemoryLimit::toMegabytes($supervisor->options->memory))) {
            return;
        }

        if (($memoryUsage = $supervisor->memoryUsage()) > $limit) {
            event((new SupervisorOutOfMemory($supervisor))->setMemoryUsage($memoryUsage));

            $supervisor->terminate(12);
        }
    }
}
