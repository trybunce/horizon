<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Http\Request;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\RedisQueue;

class PerformJobsController extends Controller
{
    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queues;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @return void
     */
    public function __construct(JobRepository $jobs, QueueFactory $queues)
    {
        parent::__construct();

        $this->jobs = $jobs;
        $this->queues = $queues;
    }

    /**
     * Run the given delayed job now.
     *
     * @param  string  $id
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function store($id)
    {
        return match ($status = $this->perform($id)) {
            204 => response()->noContent(),
            404 => response()->json(['message' => 'The job could not be found.'], $status),
            409 => response()->json(['message' => 'The job is no longer delayed.'], $status),
            default => response()->json(['message' => 'Only jobs on a Redis connection can be performed now.'], $status),
        };
    }

    /**
     * Run the given delayed jobs now.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function storeMany(Request $request)
    {
        $ids = $this->jobIds($request);

        $performed = collect($ids)->filter(fn ($id) => $this->perform($id) === 204)->count();

        return ['performed' => $performed, 'skipped' => count($ids) - $performed];
    }

    /**
     * Move the given delayed job onto its queue.
     *
     * @param  string  $id
     * @return int
     */
    protected function perform($id)
    {
        if (is_null($job = $this->jobs->getJobs([$id])->first())) {
            return 404;
        }

        if (! in_array($job->connection, $this->redisConnections(), true) ||
            ! ($queue = $this->queues->connection($job->connection)) instanceof RedisQueue) {
            return 422;
        }

        if ($job->status !== 'pending' || ! $queue->performNow($job->queue, $job->payload)) {
            return 409;
        }

        $this->jobs->migrated($job->connection, $job->queue, collect([new JobPayload($job->payload)]));

        return 204;
    }
}
