<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Support\InteractsWithTime;
use Laravel\Horizon\Events\JobDeleted;
use Laravel\Horizon\Events\JobFailed;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobReleased;
use Laravel\Horizon\Events\JobReserved;
use Laravel\Horizon\Events\JobsMigrated;
use Laravel\Horizon\JobLogger;

class LogJobLifecycle
{
    use InteractsWithTime;

    /**
     * The job logger instance.
     *
     * @var \Laravel\Horizon\JobLogger
     */
    public $logger;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\JobLogger  $logger
     * @return void
     */
    public function __construct(JobLogger $logger)
    {
        $this->logger = $logger;
    }

    /**
     * Log a job that was queued.
     *
     * @param  \Laravel\Horizon\Events\JobPending  $event
     * @return void
     */
    public function pending(JobPending $event)
    {
        $delay = $event->payload->decoded['delay'] ?? null;

        $this->logger->job(
            'debug', 'job.pending', $event->payload, $event->connectionName, $event->queue,
            "queued onto [{$event->queue}]".(is_numeric($delay) && $delay > 0 ? " (delayed {$delay}s)" : '')
        );

        if ($event->payload->isRetry()) {
            $this->retried($event);
        }
    }

    /**
     * Log a failed job that was pushed again as a retry.
     *
     * @param  \Laravel\Horizon\Events\JobPending  $event
     * @return void
     */
    protected function retried(JobPending $event)
    {
        $failedId = $event->payload->retryOf();

        $this->logger->log('info', "[job:{$failedId}] retried as [job:{$event->payload->id()}]", [
            'event' => 'job.retried',
            'job_id' => $failedId,
            'job' => $event->payload->displayName(),
            'connection' => $event->connectionName,
            'queue' => $event->queue,
            'retry_id' => $event->payload->id(),
        ]);
    }

    /**
     * Log a job that a worker picked up.
     *
     * @param  \Laravel\Horizon\Events\JobReserved  $event
     * @return void
     */
    public function reserved(JobReserved $event)
    {
        $this->logger->job(
            'debug', 'job.reserved', $event->payload, $event->connectionName, $event->queue,
            "reserved from [{$event->queue}] and started processing"
        );
    }

    /**
     * Log a job that finished without failing.
     *
     * @param  \Laravel\Horizon\Events\JobDeleted  $event
     * @return void
     */
    public function completed(JobDeleted $event)
    {
        if ($event->job->hasFailed()) {
            return;
        }

        $this->logger->job(
            'debug', 'job.completed', $event->payload, $event->connectionName, $event->queue,
            "completed on [{$event->queue}]"
        );
    }

    /**
     * Log a job that went back onto its queue.
     *
     * @param  \Laravel\Horizon\Events\JobReleased  $event
     * @return void
     */
    public function released(JobReleased $event)
    {
        $delay = $this->secondsUntil($event->delay ?? 0);

        $this->logger->job(
            'info', 'job.released', $event->payload, $event->connectionName, $event->queue,
            "released back to [{$event->queue}] (delay={$delay}s)",
            ['delay' => $delay]
        );
    }

    /**
     * Log a job that failed for the last time.
     *
     * @param  \Laravel\Horizon\Events\JobFailed  $event
     * @return void
     */
    public function failed(JobFailed $event)
    {
        $this->logger->job(
            'error', 'job.failed', $event->payload, $event->connectionName, $event->queue,
            "failed on [{$event->queue}] and will not be retried (".class_basename($event->exception).')',
            ['exception' => get_class($event->exception), 'message' => $event->exception->getMessage()]
        );
    }

    /**
     * Log jobs that moved onto their ready queue.
     *
     * @param  \Laravel\Horizon\Events\JobsMigrated  $event
     * @return void
     */
    public function migrated(JobsMigrated $event)
    {
        foreach ($event->payloads as $payload) {
            $this->logger->job(
                'info', 'job.migrated', $payload, $event->connectionName, $event->queue,
                "migrated to [{$event->queue}] and is ready to run"
            );
        }
    }
}
