<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\ListsJobsByState;

class CompletedJobsController extends Controller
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
     * Get all of the completed jobs.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function index(Request $request)
    {
        if (($filters = $this->jobFilters($request)) && $this->jobs instanceof ListsJobsByState) {
            return [
                'jobs' => $this->jobs
                    ->getFiltered('completed', $request->query('starting_at', -1), $filters)
                    ->map(fn ($job) => $this->decode($job))
                    ->values(),
                'total' => null,
            ];
        }

        $jobs = $this->jobs
            ->getCompleted($request->query('starting_at', -1))
            ->map(function ($job) {
                $job->payload = $this->decodePayload($job->payload);

                return $job;
            })
            ->values();

        return [
            'jobs' => $jobs,
            'total' => $this->jobs->countCompleted(),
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

        return $job;
    }
}
