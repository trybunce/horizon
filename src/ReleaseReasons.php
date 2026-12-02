<?php

namespace Laravel\Horizon;

class ReleaseReasons
{
    /**
     * The reason the current job will be released, keyed by job ID.
     *
     * @var array
     */
    protected $reasons = [];

    /**
     * Remember why the given job is about to be released.
     *
     * A worker runs one job at a time, so only the latest reason is kept.
     *
     * @param  string  $jobId
     * @param  string  $reason
     * @return void
     */
    public function set($jobId, $reason)
    {
        $this->reasons = [$jobId => $reason];
    }

    /**
     * Get and forget the reason the given job was released.
     *
     * @param  string  $jobId
     * @return string
     */
    public function pull($jobId)
    {
        $reason = $this->reasons[$jobId] ?? 'released';

        $this->reasons = [];

        return $reason;
    }
}
