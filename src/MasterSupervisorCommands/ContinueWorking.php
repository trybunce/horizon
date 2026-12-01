<?php

namespace Laravel\Horizon\MasterSupervisorCommands;

use Laravel\Horizon\MasterSupervisor;

class ContinueWorking
{
    /**
     * Process the command.
     *
     * @param  \Laravel\Horizon\MasterSupervisor  $master
     * @param  array  $options
     * @return void
     */
    public function process(MasterSupervisor $master, array $options)
    {
        $master->continue();
    }
}
