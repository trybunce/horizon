<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Jobs\RetryFailedJob;

class RetryController extends Controller
{
    /**
     * Retry a failed job.
     *
     * @param  string  $id
     * @return void
     */
    public function store($id)
    {
        dispatch(new RetryFailedJob($id));
    }

    /**
     * Retry the given failed jobs, ignoring the ones that have not failed.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @return array
     */
    public function storeMany(Request $request, JobRepository $jobs)
    {
        $ids = array_filter($this->jobIds($request), fn ($id) => ! is_null($jobs->findFailed($id)));

        foreach ($ids as $id) {
            dispatch(new RetryFailedJob($id));
        }

        return ['retried' => count($ids)];
    }
}
