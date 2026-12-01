<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Validation\Rule;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\RedisQueue;
use Laravel\Horizon\UniqueLockReleaser;

class QueuesController extends Controller
{
    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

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
     * @param  \Laravel\Horizon\UniqueLockReleaser  $locks
     * @return void
     */
    public function __construct(JobRepository $jobs, UniqueLockReleaser $locks)
    {
        parent::__construct();

        $this->jobs = $jobs;
        $this->locks = $locks;
    }

    /**
     * Delete all of the jobs waiting on the given queue.
     *
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @param  string  $connection
     * @param  string  $queue
     * @return array
     */
    public function destroy(QueueFactory $queues, $connection, $queue)
    {
        validator(['connection' => $connection, 'queue' => $queue], [
            'connection' => ['required', 'string', Rule::in($this->redisConnections())],
            'queue' => ['required', 'string', 'max:255', 'not_regex:/:(delayed|reserved|notify)$/'],
        ])->validate();

        $queues = $queues->connection($connection);

        if ($queues instanceof RedisQueue) {
            $this->locks->releaseForQueue($queues, $queue);
        }

        if (method_exists($this->jobs, 'purge')) {
            $this->jobs->purge($queue);
        }

        return ['deleted' => $queues->clear($queue)];
    }
}
