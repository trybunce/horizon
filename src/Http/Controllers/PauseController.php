<?php

namespace Laravel\Horizon\Http\Controllers;

use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\MasterSupervisorCommands\ContinueWorking;
use Laravel\Horizon\MasterSupervisorCommands\Pause;
use Laravel\Horizon\QueuePauser;

class PauseController extends Controller
{
    /**
     * Pause every running master supervisor.
     *
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @param  \Laravel\Horizon\Contracts\HorizonCommandQueue  $commands
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function store(MasterSupervisorRepository $masters, HorizonCommandQueue $commands)
    {
        if (empty($names = $masters->names())) {
            return $this->noRunningMasters();
        }

        $this->pushToMasters($commands, $names, Pause::class);

        return response()->noContent();
    }

    /**
     * Instruct every running master supervisor to continue working and lift the pause of all queues.
     *
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @param  \Laravel\Horizon\Contracts\HorizonCommandQueue  $commands
     * @param  \Laravel\Horizon\QueuePauser  $pauser
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function destroy(MasterSupervisorRepository $masters, HorizonCommandQueue $commands, QueuePauser $pauser)
    {
        if (empty($names = $masters->names())) {
            return $this->noRunningMasters();
        }

        $this->pushToMasters($commands, $names, ContinueWorking::class);

        $pauser->resumeAll();

        return response()->noContent();
    }

    /**
     * Push the given command onto the command queue of each given master supervisor.
     *
     * @param  \Laravel\Horizon\Contracts\HorizonCommandQueue  $commands
     * @param  array  $names
     * @param  string  $command
     * @return void
     */
    protected function pushToMasters(HorizonCommandQueue $commands, array $names, $command)
    {
        foreach ($names as $name) {
            $commands->push(MasterSupervisor::commandQueueFor($name), $command);
        }
    }

    /**
     * Get the response for when no master supervisor is running.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function noRunningMasters()
    {
        return response()->json(['message' => 'No master supervisors are running.'], 409);
    }
}
