<?php

namespace Laravel\Horizon\Listeners;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\LostJobReleaser;

class ReleaseLostJobs
{
    /**
     * The last time the jobs in progress were checked.
     *
     * @var \Carbon\CarbonImmutable
     */
    public $lastChecked;

    /**
     * How many minutes to wait in between each check.
     *
     * @var int
     */
    public $frequency = 1;

    /**
     * Handle the event.
     *
     * @param  \Laravel\Horizon\Events\MasterSupervisorLooped  $event
     * @return void
     */
    public function handle(MasterSupervisorLooped $event)
    {
        if (! config('horizon.release_lost_jobs', true) ||
            (isset($this->lastChecked) && $this->lastChecked->gt(CarbonImmutable::now()->subMinutes($this->frequency)))) {
            return;
        }

        $this->lastChecked = CarbonImmutable::now();

        app(LostJobReleaser::class)->release();
    }
}
