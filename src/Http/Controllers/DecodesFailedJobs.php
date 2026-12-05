<?php

namespace Laravel\Horizon\Http\Controllers;

trait DecodesFailedJobs
{
    /**
     * Decode the given failed job for the dashboard.
     *
     * @param  object  $job
     * @return object
     */
    protected function decode($job)
    {
        $job->payload = $this->decodePayload($job->payload);

        $job->previous_attempts = json_decode($job->previous_attempts ?? '[]') ?: [];

        $job->arguments = json_decode($job->arguments ?? '');

        $job->exception = mb_convert_encoding($job->exception, 'UTF-8');

        $job->context = json_decode($job->context ?? '');

        $job->retried_by = collect(! is_null($job->retried_by) ? json_decode($job->retried_by) : [])
                    ->sortByDesc('retried_at')->values();

        return $job;
    }
}
