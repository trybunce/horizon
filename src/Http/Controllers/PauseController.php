<?php

namespace Laravel\Horizon\Http\Controllers;

use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\MasterSupervisorCommands\ContinueWorking;
use Laravel\Horizon\MasterSupervisorCommands\Pause;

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
        return $this->sendToMasters($masters, $commands, Pause::class);
    }

    /**
     * Instruct every running master supervisor to continue working.
     *
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @param  \Laravel\Horizon\Contracts\HorizonCommandQueue  $commands
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function destroy(MasterSupervisorRepository $masters, HorizonCommandQueue $commands)
    {
        return $this->sendToMasters($masters, $commands, ContinueWorking::class);
    }

    /**
     * Push the given command onto the command queue of every running master supervisor.
     *
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @param  \Laravel\Horizon\Contracts\HorizonCommandQueue  $commands
     * @param  string  $command
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    protected function sendToMasters(MasterSupervisorRepository $masters, HorizonCommandQueue $commands, $command)
    {
        if (empty($names = $masters->names())) {
            return response()->json(['message' => 'No master supervisors are running.'], 409);
        }

        foreach ($names as $name) {
            $commands->push(MasterSupervisor::commandQueueFor($name), $command);
        }

        return response()->noContent();
    }
}
