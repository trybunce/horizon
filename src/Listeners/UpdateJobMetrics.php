<?php

namespace Laravel\Horizon\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Jobs\RedisJob;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Events\JobDeleted;
use Laravel\Horizon\Events\JobFailed;
use Laravel\Horizon\Events\JobReleased;
use Laravel\Horizon\Events\JobReserved;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\JobResourceMeter;
use Laravel\Horizon\Stopwatch;

class UpdateJobMetrics
{
    /**
     * The metrics repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\MetricsRepository
     */
    public $metrics;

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
     * @param  \Laravel\Horizon\Contracts\MetricsRepository  $metrics
     * @param  \Laravel\Horizon\Stopwatch  $watch
     * @param  \Laravel\Horizon\JobResourceMeter|null  $meter
     * @return void
     */
    public function __construct(MetricsRepository $metrics, Stopwatch $watch, ?JobResourceMeter $meter = null)
    {
        $this->watch = $watch;
        $this->metrics = $metrics;
        $this->meter = $meter ?? app(JobResourceMeter::class);
    }

    /**
     * Stop gathering metrics for a job.
     *
     * The memory and CPU figures, when measured, go along with the runtime. Repositories
     * that do not take them simply ignore the extra argument.
     *
     * @param  \Laravel\Horizon\Events\JobDeleted  $event
     * @return void
     */
    public function handle(JobDeleted $event)
    {
        if ($event->job->hasFailed()) {
            return;
        }

        $time = $this->watch->check($id = $event->payload->id()) ?: 0;

        $resources = $this->meter->stop($id);

        $this->metrics->incrementQueue(
            $event->job->getQueue(), $time, $resources
        );

        $this->metrics->incrementJob(
            $event->payload->displayName(), $time, $resources
        );

        $this->watch->forget($id);
    }

    /**
     * Record how long a job waited on its queue before it was reserved.
     *
     * Later attempts are skipped, as the time a released job became available again is unknown.
     *
     * @param  \Laravel\Horizon\Events\JobReserved  $event
     * @return void
     */
    public function reserved(JobReserved $event)
    {
        if (! method_exists($this->metrics, 'recordWait') ||
            ($event->payload->decoded['attempts'] ?? 1) > 1 ||
            is_null($availableAt = $event->payload->availableAt())) {
            return;
        }

        $this->metrics->recordWait(
            $event->payload->displayName(),
            $event->queue,
            max(CarbonImmutable::now()->getPreciseTimestamp(3) - $availableAt * 1000, 0)
        );
    }

    /**
     * Count a job that went back onto its queue to be tried again.
     *
     * @param  \Laravel\Horizon\Events\JobReleased  $event
     * @return void
     */
    public function released(JobReleased $event)
    {
        if (method_exists($this->metrics, 'incrementCounter')) {
            $this->metrics->incrementCounter($event->payload->displayName(), $event->queue, 'released');
        }
    }

    /**
     * Count a job that failed for the last time.
     *
     * @param  \Laravel\Horizon\Events\JobFailed  $event
     * @return void
     */
    public function failed(JobFailed $event)
    {
        if (method_exists($this->metrics, 'incrementCounter')) {
            $this->metrics->incrementCounter($event->payload->displayName(), $event->queue, 'failed');
        }
    }

    /**
     * Count an attempt that ran longer than its timeout.
     *
     * @param  \Illuminate\Queue\Events\JobTimedOut  $event
     * @return void
     */
    public function timedOut(JobTimedOut $event)
    {
        if (! $event->job instanceof RedisJob || ! method_exists($this->metrics, 'incrementCounter')) {
            return;
        }

        $this->metrics->incrementCounter(
            (new JobPayload($event->job->getReservedJob()))->displayName(), $event->job->getQueue(), 'timed_out'
        );
    }
}
