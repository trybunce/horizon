<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\ListsJobsByState;
use Laravel\Horizon\StaleReservedJobs;

class ReservedJobsController extends Controller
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
     * Get the jobs that are currently being processed.
     *
     * Each job is marked as stale when its worker no longer appears to be running it.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Laravel\Horizon\StaleReservedJobs  $stale
     * @return array
     */
    public function index(Request $request, StaleReservedJobs $stale)
    {
        if (! $this->jobs instanceof ListsJobsByState) {
            return ['jobs' => [], 'total' => null];
        }

        $filters = $this->jobFilters($request);

        $jobs = $stale
            ->mark($this->jobs->getReserved($request->query('starting_at', -1), $filters))
            ->map(fn ($job) => $this->decode($job))
            ->values();

        return [
            'jobs' => $jobs,
            'total' => $filters ? null : $this->jobs->countReserved(),
        ];
    }

    /**
     * Remove the stale jobs from the jobs in progress.
     *
     * @param  \Laravel\Horizon\StaleReservedJobs  $stale
     * @return array
     */
    public function destroyStale(StaleReservedJobs $stale)
    {
        return ['cleared' => $stale->clear()];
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

        return $job;
    }
}
