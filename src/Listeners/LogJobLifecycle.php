<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Queue\Events\JobInterrupted;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\QueueFailedOver;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Support\InteractsWithTime;
use Illuminate\Support\Str;
use Laravel\Horizon\Events\JobDeleted;
use Laravel\Horizon\Events\JobFailed;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobReleased;
use Laravel\Horizon\Events\JobReserved;
use Laravel\Horizon\Events\JobsMigrated;
use Laravel\Horizon\Events\JobsMoved;
use Laravel\Horizon\Exceptions\RetryWindowExpired;
use Laravel\Horizon\JobLogger;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Locks\DebouncedJobs;
use Laravel\Horizon\PayloadSizes;
use Laravel\Horizon\ReleaseReasons;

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
     * The release reasons of the current worker.
     *
     * @var \Laravel\Horizon\ReleaseReasons
     */
    public $reasons;

    /**
     * The time a failed-over push was last logged, keyed by connection.
     *
     * @var array
     */
    protected static $failedOverAt = [];

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\JobLogger  $logger
     * @param  \Laravel\Horizon\ReleaseReasons  $reasons
     * @return void
     */
    public function __construct(JobLogger $logger, ReleaseReasons $reasons)
    {
        $this->logger = $logger;
        $this->reasons = $reasons;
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

        $this->warnIfAvailableAfterRetryUntil($event);

        $this->warnIfPayloadIsLarge($event);
    }

    /**
     * Warn about a job whose payload is over the configured warning size.
     *
     * Every large payload is logged, whatever share of the payload sizes is sampled.
     *
     * @param  \Laravel\Horizon\Events\JobPending  $event
     * @return void
     */
    protected function warnIfPayloadIsLarge(JobPending $event)
    {
        if (! PayloadSizes::enabled() || ! PayloadSizes::isLarge($bytes = strlen($event->payload->value))) {
            return;
        }

        $this->logger->job(
            'warning', 'job.payload_large', $event->payload, $event->connectionName, $event->queue,
            'has a payload of '.PayloadSizes::readable($bytes).', over the warning size of '.PayloadSizes::readable(PayloadSizes::warnBytes()),
            ['bytes' => $bytes, 'warn_bytes' => PayloadSizes::warnBytes()]
        );
    }

    /**
     * Warn about a delayed job whose delay alone takes it past its retryUntil deadline.
     *
     * @param  \Laravel\Horizon\Events\JobPending  $event
     * @return void
     */
    protected function warnIfAvailableAfterRetryUntil(JobPending $event)
    {
        $delay = $event->delay ?? $event->payload->decoded['delay'] ?? null;
        $retryUntil = $event->payload->decoded['retryUntil'] ?? null;
        $pushedAt = $event->payload->decoded['pushedAt'] ?? null;

        if (! is_numeric($delay) || $delay <= 0 || ! is_numeric($retryUntil) || ! is_numeric($pushedAt) ||
            ($availableAt = (int) floor($pushedAt) + (int) $delay) <= $retryUntil) {
            return;
        }

        $window = (int) $retryUntil - (int) floor($pushedAt);

        $this->logger->job(
            'warning', 'job.retry_until_before_available', $event->payload, $event->connectionName, $event->queue,
            "is delayed {$delay}s but its retryUntil() only allows {$window}s from dispatch, so it will fail without running",
            ['delay' => (int) $delay, 'retry_until' => (int) $retryUntil, 'available_at' => $availableAt, 'retry_window_seconds' => $window]
        );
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
        if ($event->job->hasFailed() || app(DebouncedJobs::class)->has($event->job)) {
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
        $context = $this->reasons->context($event->payload->id());

        $reason = $this->reasons->pull($event->payload->id());

        $delay = $this->secondsUntil($event->delay ?? 0);

        $this->logger->job(
            in_array($reason, ['exception', 'throttled_exception']) ? 'warning' : 'info', 'job.released', $event->payload, $event->connectionName, $event->queue,
            "released back to [{$event->queue}] (reason={$reason}, delay={$delay}s)",
            array_merge(['reason' => $reason, 'delay' => $delay], $context)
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
            array_merge(
                ['exception' => get_class($event->exception), 'message' => $event->exception->getMessage()],
                $event->exception instanceof RetryWindowExpired ? $event->exception->context() : []
            )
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
        if (Str::endsWith((string) $event->from, ':reserved')) {
            $this->reservationsExpired($event);

            return;
        }

        foreach ($event->payloads as $payload) {
            $this->logger->job(
                'info', 'job.migrated', $payload, $event->connectionName, $event->queue,
                "migrated to [{$event->queue}] and is ready to run"
            );
        }
    }

    /**
     * Log reserved jobs that were put back because "retry_after" ran out.
     *
     * Either the worker died, or the job is still running and a second copy will now start.
     *
     * @param  \Laravel\Horizon\Events\JobsMigrated  $event
     * @return void
     */
    protected function reservationsExpired(JobsMigrated $event)
    {
        $retryAfter = config("queue.connections.{$event->connectionName}.retry_after");

        foreach ($event->payloads as $payload) {
            $this->logger->job(
                'warning', 'job.reservation_expired', $payload, $event->connectionName, $event->queue,
                "was still reserved when retry_after ({$retryAfter}s) ran out and was put back on [{$event->queue}]",
                ['reason' => 'reservation_expired', 'retry_after' => $retryAfter, 'attempt' => $payload->decoded['attempts'] ?? null]
            );
        }
    }

    /**
     * Log jobs that were moved onto another queue, with who moved them.
     *
     * @param  \Laravel\Horizon\Events\JobsMoved  $event
     * @return void
     */
    public function moved(JobsMoved $event)
    {
        $count = $event->payloads->count();

        $this->logger->log('warning', "Moved {$count} ".($event->delayed ? 'delayed ' : '').Str::plural('job', $count)
            ." from [{$event->connection}:{$event->from}] to [{$event->toConnection}:{$event->to}]", [
                'event' => 'queue.jobs_moved',
                'connection' => $event->connection,
                'queue' => $event->from,
                'to_connection' => $event->toConnection,
                'to_queue' => $event->to,
                'delayed' => $event->delayed,
                'count' => $count,
                'jobs' => $event->payloads->countBy(fn ($payload) => $payload->decoded['displayName'] ?? 'unknown')->all(),
                'origin' => $event->origin,
                'user' => $event->user,
            ]);
    }

    /**
     * Log a job that ran longer than its timeout.
     *
     * @param  \Illuminate\Queue\Events\JobTimedOut  $event
     * @return void
     */
    public function timedOut(JobTimedOut $event)
    {
        if (! $event->job instanceof RedisJob) {
            return;
        }

        $willRetry = ! $event->job->hasFailed();

        $timeout = $event->timeout ?? null;

        $this->logger->job(
            'warning', 'job.timed_out', new JobPayload($event->job->getReservedJob()), $event->connectionName, $event->job->getQueue(),
            'timed out'.($timeout === null ? '' : " after {$timeout}s")." on [{$event->job->getQueue()}] and ".($willRetry ? 'will be retried' : 'was marked as failed'),
            ['timeout' => $timeout, 'will_retry' => $willRetry]
        );
    }

    /**
     * Log a running job whose worker was told to stop.
     *
     * @param  \Illuminate\Queue\Events\JobInterrupted  $event
     * @return void
     */
    public function interrupted(JobInterrupted $event)
    {
        if (! $event->job instanceof RedisJob || $event->signal === SIGALRM) {
            return;
        }

        $payload = new JobPayload($event->job->getReservedJob());

        $this->reasons->set($payload->id(), 'interrupted');

        $signal = $this->signalName($event->signal);

        $this->logger->job(
            'info', 'job.interrupted', $payload, $event->connectionName, $event->job->getQueue(),
            "was interrupted by {$signal} while running on [{$event->job->getQueue()}]",
            ['signal' => $signal]
        );
    }

    /**
     * Log a push that the failover driver sent to another connection.
     *
     * Only the first failure on a connection in a minute is logged, so an outage does not flood the log.
     *
     * @param  \Illuminate\Queue\Events\QueueFailedOver  $event
     * @return void
     */
    public function failedOver(QueueFailedOver $event)
    {
        $connection = (string) $event->connectionName;

        if ((static::$failedOverAt[$connection] ?? 0) > time() - 60) {
            return;
        }

        static::$failedOverAt[$connection] = time();

        $this->logger->log('warning', "A push to the [{$connection}] connection failed and the job was sent to the next failover connection, where Horizon may not see it", [
            'event' => 'queue.failed_over',
            'connection' => $connection,
            'job' => is_object($event->command) ? get_class($event->command) : (string) $event->command,
            'exception' => get_class($event->exception),
            'message' => $event->exception->getMessage(),
        ]);
    }

    /**
     * Get the readable name of the given signal.
     *
     * @param  int  $signal
     * @return string
     */
    protected function signalName($signal)
    {
        return match ($signal) {
            SIGTERM => 'SIGTERM',
            SIGINT => 'SIGINT',
            SIGQUIT => 'SIGQUIT',
            SIGUSR2 => 'SIGUSR2',
            default => "signal {$signal}",
        };
    }
}
