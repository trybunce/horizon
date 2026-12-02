<?php

namespace Laravel\Horizon\Listeners;

use Laravel\Horizon\Events\JobReserved;
use Laravel\Horizon\JobResourceMeter;
use Laravel\Horizon\Stopwatch;

class StartTimingJob
{
    /**
     * The stopwatch instance.
     *
     * @var \Laravel\Horizon\Stopwatch
     */
    public $watch;

    /**
     * The job resource meter instance.
     *
     * @var \Laravel\Horizon\JobResourceMeter
     */
    public $meter;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Stopwatch  $watch
     * @param  \Laravel\Horizon\JobResourceMeter|null  $meter
     * @return void
     */
    public function __construct(Stopwatch $watch, ?JobResourceMeter $meter = null)
    {
        $this->watch = $watch;
        $this->meter = $meter ?? app(JobResourceMeter::class);
    }

    /**
     * Handle the event.
     *
     * @param  \Laravel\Horizon\Events\JobReserved  $event
     * @return void
     */
    public function handle(JobReserved $event)
    {
        $this->watch->start($id = $event->payload->id());

        $this->meter->start($id);
    }
}
