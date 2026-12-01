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
     * The details of the reason the current job will be released, keyed by job ID.
     *
     * @var array
     */
    protected $contexts = [];

    /**
     * Remember why the given job is about to be released.
     *
     * A worker runs one job at a time, so only the latest reason is kept.
     *
     * @param  string  $jobId
     * @param  string  $reason
     * @param  array  $context
     * @return void
     */
    public function set($jobId, $reason, array $context = [])
    {
        $this->reasons = [$jobId => $reason];
        $this->contexts = [$jobId => $context];
    }

    /**
     * Get the details of the reason the given job will be released.
     *
     * @param  string  $jobId
     * @return array
     */
    public function context($jobId)
    {
        return $this->contexts[$jobId] ?? [];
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
        $this->contexts = [];

        return $reason;
    }
}
