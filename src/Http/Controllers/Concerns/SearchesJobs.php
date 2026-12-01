<?php

namespace Laravel\Horizon\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Laravel\Horizon\JobSearch;

trait SearchesJobs
{
    /**
     * Search the jobs of the given type set when the request has a "name" query.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $type
     * @return array|null
     */
    protected function searchJobs(Request $request, $type)
    {
        $query = $request->query('name');

        if (! is_string($query) || trim($query) === '' || ! method_exists($this->jobs, 'search')) {
            return null;
        }

        $results = $this->jobs->search($type, new JobSearch($query), $request->query('starting_at') ?: -1);

        return [
            'jobs' => $results['jobs']->map(fn ($job) => $this->decode($job))->values(),
            'total' => $results['total'],
        ];
    }
}
