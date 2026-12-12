<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\MasterSupervisorCommands\StopJob;
use Laravel\Horizon\StaleReservedJobs;

class StopJobController extends Controller
{
    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @return void
     */
    public function __construct(JobRepository $jobs)
    {
        parent::__construct();

        $this->jobs = $jobs;
    }

    /**
     * Stop the given running job.
     *
     * A job whose worker is gone can not be stopped, so it is refused instead of being marked as stopped.
     *
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @param  \Laravel\Horizon\Contracts\HorizonCommandQueue  $commands
     * @param  \Laravel\Horizon\StaleReservedJobs  $stale
     * @param  string  $id
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function store(MasterSupervisorRepository $masters, HorizonCommandQueue $commands, StaleReservedJobs $stale, $id)
    {
        if (is_null($job = $this->jobs->getJobs([$id])->first())) {
            return response()->json(['message' => 'The job could not be found.'], 404);
        }

        if ($job->status !== 'reserved' || empty($job->pid) || empty($job->host) ||
            ! in_array($job->connection, $this->redisConnections(), true)) {
            return response()->json(['message' => 'Only running jobs on a Redis connection can be stopped.'], 422);
        }

        // Master supervisor names are the host's base name followed by a random token...
        $names = collect($masters->names())
            ->filter(fn ($name) => Str::beforeLast($name, '-') === $job->host)
            ->values();

        if ($names->isEmpty() || $stale->isStale($job)) {
            return response()->json([
                'message' => 'The worker running this job is no longer running.',
                'stale' => true,
            ], 409);
        }

        if (method_exists($this->jobs, 'markAsStopped')) {
            $this->jobs->markAsStopped($id);
        }

        foreach ($names as $name) {
            $commands->push(MasterSupervisor::commandQueueFor($name), StopJob::class, [
                'id' => $id, 'pid' => (int) $job->pid, 'host' => $job->host,
            ]);
        }

        return response()->noContent(202);
    }
}
