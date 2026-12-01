<?php

namespace Laravel\Horizon\Http\Controllers;

use Laravel\Horizon\QueuePauser;

class QueuePauseController extends Controller
{
    /**
     * Pause the given queue.
     *
     * @param  \Laravel\Horizon\QueuePauser  $pauser
     * @param  string  $connection
     * @param  string  $queue
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function store(QueuePauser $pauser, $connection, $queue)
    {
        if ($response = $this->rejectInvalidRequest($pauser, $connection, $queue)) {
            return $response;
        }

        $pauser->pause($connection, $queue);

        return response()->noContent();
    }

    /**
     * Resume the given queue.
     *
     * @param  \Laravel\Horizon\QueuePauser  $pauser
     * @param  string  $connection
     * @param  string  $queue
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function destroy(QueuePauser $pauser, $connection, $queue)
    {
        if ($response = $this->rejectInvalidRequest($pauser, $connection, $queue)) {
            return $response;
        }

        $pauser->resume($connection, $queue);

        return response()->noContent();
    }

    /**
     * Lift the pause of all queues.
     *
     * @param  \Laravel\Horizon\QueuePauser  $pauser
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function resumeAll(QueuePauser $pauser)
    {
        if (! $pauser->supportsPausingAll()) {
            return response()->json(['message' => 'Pausing all queues is not supported in this environment.'], 409);
        }

        $pauser->resumeAll();

        return response()->noContent();
    }

    /**
     * Get an error response if the given queue can not be paused or resumed.
     *
     * @param  \Laravel\Horizon\QueuePauser  $pauser
     * @param  string  $connection
     * @param  string  $queue
     * @return \Illuminate\Http\JsonResponse|null
     */
    protected function rejectInvalidRequest(QueuePauser $pauser, $connection, $queue)
    {
        if ((config('queue.connections')[$connection]['driver'] ?? null) !== 'redis') {
            return response()->json(['message' => 'The connection must be a configured Redis queue connection.'], 422);
        }

        if (! preg_match('/^[^\s,]+(,[^\s,]+)*$/', $queue)) {
            return response()->json(['message' => 'The queue must be a queue name or a comma-separated list of queue names.'], 422);
        }

        if (! $pauser->supported()) {
            return response()->json(['message' => 'Queue pausing is not supported in this environment.'], 409);
        }

        return null;
    }
}
