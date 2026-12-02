<?php

namespace Laravel\Horizon\Listeners;

use Laravel\Horizon\Contracts\TrendRepository;
use Laravel\Horizon\Events\JobFailed;
use Laravel\Horizon\Events\MasterSupervisorLooped;

class RecordTrends
{
    /**
     * The trend repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\TrendRepository
     */
    public $trends;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Contracts\TrendRepository  $trends
     * @return void
     */
    public function __construct(TrendRepository $trends)
    {
        $this->trends = $trends;
    }

    /**
     * Sample the queues once per trend interval.
     *
     * @param  \Laravel\Horizon\Events\MasterSupervisorLooped  $event
     * @return void
     */
    public function handle(MasterSupervisorLooped $event)
    {
        $this->trends->sample();
    }

    /**
     * Count a job that failed for the last time.
     *
     * @param  \Laravel\Horizon\Events\JobFailed  $event
     * @return void
     */
    public function failed(JobFailed $event)
    {
        $this->trends->recordFailure($event->queue);
    }
}
