<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\ListsJobsByState;

class QueueJobsController extends Controller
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
     * Get the jobs waiting on the given queue, in the order they will be processed.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @param  string  $queue
     * @return array
     */
    public function index(Request $request, QueueFactory $queues, $queue)
    {
        $connection = $request->query('connection')
            ?: Arr::first((array) config('horizon.defaults'))['connection'] ?? 'redis';

        validator(['connection' => $connection, 'queue' => $queue], [
            'connection' => ['string', Rule::in($this->redisConnections())],
            'queue' => ['string', 'max:255', 'not_regex:/:(delayed|reserved|notify)$/'],
        ])->validate();

        $filters = Arr::only($this->jobFilters($request), ['name']);

        if (! $this->jobs instanceof ListsJobsByState) {
            return ['jobs' => [], 'total' => null];
        }

        $jobs = $this->jobs
            ->getPendingForQueue($connection, $queue, $request->query('starting_at', -1), $filters)
            ->map(function ($job) {
                $job->payload = json_decode($job->payload);

                return $job;
            })
            ->values();

        return [
            'jobs' => $jobs,
            'total' => $filters ? null : $queues->connection($connection)->readyNow($queue),
        ];
    }

    /**
     * Get the names of the queue connections that use the Redis driver.
     *
     * @return array
     */
    protected function redisConnections()
    {
        return collect(config('queue.connections', []))
            ->filter(fn ($config) => ($config['driver'] ?? null) === 'redis')
            ->keys()
            ->all();
    }
}
