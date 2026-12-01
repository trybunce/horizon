<?php

namespace Laravel\Horizon\Locks;

use WeakMap;

class DebouncedJobs
{
    /**
     * The queue jobs that were superseded by a newer dispatch.
     *
     * @var \WeakMap
     */
    protected $jobs;

    /**
     * Create a new debounced jobs instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->jobs = new WeakMap;
    }

    /**
     * Remember that the given queue job was superseded and will be deleted without running.
     *
     * @param  object  $job
     * @return void
     */
    public function mark($job)
    {
        $this->jobs[$job] = true;
    }

    /**
     * Determine if the given queue job was superseded.
     *
     * @param  object  $job
     * @return bool
     */
    public function has($job)
    {
        return isset($this->jobs[$job]);
    }
}
