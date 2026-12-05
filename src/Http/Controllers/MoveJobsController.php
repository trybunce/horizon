<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Horizon\Alerts\Fleet;
use Laravel\Horizon\JobMover;

class MoveJobsController extends Controller
{
    /**
     * The job mover instance.
     *
     * @var \Laravel\Horizon\JobMover
     */
    public $mover;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\JobMover  $mover
     * @return void
     */
    public function __construct(JobMover $mover)
    {
        parent::__construct();

        $this->mover = $mover;
    }

    /**
     * Get the Redis queue connections and the queues this environment's supervisors work, to move jobs to.
     *
     * @param  \Laravel\Horizon\Alerts\Fleet  $fleet
     * @return array
     */
    public function targets(Fleet $fleet)
    {
        return [
            'connections' => $this->redisConnections(),
            'queues' => collect($fleet->servedQueues())
                ->map(fn ($queue) => array_combine(['connection', 'queue'], explode(':', $queue, 2)))
                ->sortBy([['connection', 'asc'], ['queue', 'asc']])
                ->values()
                ->all(),
        ];
    }

    /**
     * Move the jobs waiting on the given queue onto another queue.
     *
     * The move is allowed when no supervisor works the target queue, which the response tells.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $connection
     * @param  string  $queue
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request, $connection, $queue)
    {
        $data = $request->validate([
            'to_queue' => ['required', 'string', 'max:255'],
            'to_connection' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', 'string', Rule::in(['ready', 'delayed', 'both'])],
            'ids' => ['nullable', 'array', 'max:'.JobMover::MAX_LIMIT],
            'ids.*' => ['required', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.JobMover::MAX_LIMIT],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $toConnection = $data['to_connection'] ?? $connection;

        try {
            $result = $this->mover->move($connection, $queue, $toConnection, $data['to_queue'], [
                'source' => $data['source'] ?? 'ready',
                'limit' => $data['limit'] ?? null,
                'ids' => $data['ids'] ?? null,
                'name' => $data['name'] ?? null,
                'dry_run' => (bool) ($data['dry_run'] ?? false),
                'origin' => 'dashboard',
                'user' => $request->user()?->getAuthIdentifier(),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result + ['unserved' => ! $this->mover->served($toConnection, $data['to_queue'])]);
    }
}
