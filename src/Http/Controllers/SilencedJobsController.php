<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Http\Controllers\Concerns\SearchesJobs;

class SilencedJobsController extends Controller
{
    use SearchesJobs;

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
     * Get all of the silenced jobs.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function index(Request $request)
    {
        if ($results = $this->searchJobs($request, 'silenced_jobs')) {
            return $results;
        }

        $jobs = $this->jobs
            ->getSilenced($request->query('starting_at', -1))
            ->map(fn ($job) => $this->decode($job))
            ->values();

        return [
            'jobs' => $jobs,
            'total' => $this->jobs->countSilenced(),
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
        $job->payload = json_decode($job->payload);

        $job->arguments = json_decode($job->arguments ?? '');

        return $job;
    }
}
