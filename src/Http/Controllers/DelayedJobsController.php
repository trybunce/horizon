<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\ListsJobsByState;

class DelayedJobsController extends Controller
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
     * Get the jobs that are waiting for their delay or backoff to pass.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function index(Request $request)
    {
        if (! $this->jobs instanceof ListsJobsByState) {
            return ['jobs' => [], 'total' => null];
        }

        $type = in_array($request->query('filter'), ['scheduled', 'retry'], true)
            ? $request->query('filter')
            : null;

        $filters = $this->jobFilters($request);

        $jobs = $this->jobs
            ->getDelayed($type, $request->query('starting_at', -1), $filters)
            ->map(fn ($job) => $this->decode($job))
            ->values();

        return [
            'jobs' => $jobs,
            'total' => $type || $filters ? null : $this->jobs->countDelayed(),
        ];
    }

    /**
     * Decode the given job.
     *
     * @param  object  $job
     * @return object
     */
    protected function decode($job)
    {
        $job->payload = $this->decodePayload($job->payload);

        $job->arguments = json_decode($job->arguments ?? '');

        $job->available_at = is_null($job->available_at) ? null : (int) $job->available_at;

        return $job;
    }
}
