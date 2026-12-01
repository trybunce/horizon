<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Http\Request;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\RedisQueue;
use Laravel\Horizon\UniqueLockReleaser;

class QueuedJobsController extends Controller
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
     * The unique lock releaser instance.
     *
     * @var \Laravel\Horizon\UniqueLockReleaser
     */
    public $locks;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @param  \Laravel\Horizon\UniqueLockReleaser  $locks
     * @return void
     */
    public function __construct(JobRepository $jobs, QueueFactory $queues, UniqueLockReleaser $locks)
    {
        parent::__construct();

        $this->jobs = $jobs;
        $this->queues = $queues;
        $this->locks = $locks;
    }

    /**
     * Delete the given pending or delayed job.
     *
     * @param  string  $id
     * @return \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
     */
    public function destroy($id)
    {
        return match ($status = $this->delete($id)) {
            204 => response()->noContent(),
            404 => response()->json(['message' => 'The job could not be found.'], $status),
            409 => response()->json(['message' => 'The job is no longer waiting on its queue.'], $status),
            default => response()->json(['message' => 'Only pending and delayed jobs on a Redis connection can be deleted.'], $status),
        };
    }

    /**
     * Delete the given pending or delayed jobs.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function destroyMany(Request $request)
    {
        $ids = $this->jobIds($request);

        $deleted = collect($ids)->filter(fn ($id) => $this->delete($id) === 204)->count();

        return ['deleted' => $deleted, 'skipped' => count($ids) - $deleted];
    }

    /**
     * Delete the given job from its queue and from Horizon's records.
     *
     * @param  string  $id
     * @return int
     */
    protected function delete($id)
    {
        if (is_null($job = $this->jobs->getJobs([$id])->first())) {
            return 404;
        }

        if ($job->status !== 'pending' || ! in_array($job->connection, $this->redisConnections(), true) ||
            ! ($queue = $this->queues->connection($job->connection)) instanceof RedisQueue) {
            return 422;
        }

        if (! $queue->deleteWaiting($job->queue, $job->payload)) {
            return 409;
        }

        if (method_exists($this->jobs, 'deleteWaiting')) {
            $this->jobs->deleteWaiting($id);
        }

        $this->locks->release([$job->payload]);

        return 204;
    }
}
