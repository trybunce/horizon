<?php

namespace Laravel\Horizon\Exceptions;

use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Throwable;

class RetryWindowExpired extends MaxAttemptsExceededException
{
    /**
     * The details of the expired retry window.
     *
     * @var array
     */
    protected $details = [];

    /**
     * Explain the given failure if the job failed because it was picked up after its retryUntil.
     *
     * @param  \Throwable  $exception
     * @param  \Illuminate\Contracts\Queue\Job  $job
     * @return static|null
     */
    public static function explain(Throwable $exception, $job)
    {
        if (! $exception instanceof MaxAttemptsExceededException ||
            $exception instanceof TimeoutExceededException ||
            $exception instanceof static) {
            return null;
        }

        $payload = $job->payload();

        $now = Carbon::now()->getTimestamp();

        if (! is_numeric($retryUntil = $payload['retryUntil'] ?? null) || $now <= $retryUntil ||
            ! is_numeric($pushedAt = $payload['pushedAt'] ?? null)) {
            return null;
        }

        $pushedAt = (int) floor($pushedAt);
        $window = (int) $retryUntil - $pushedAt;
        $since = $now - $pushedAt;
        $attempt = $job->attempts();
        $name = $payload['displayName'] ?? $job->resolveName();

        $message = $attempt <= 1
            ? "{$name} never ran: its retryUntil() allowed {$window}s from dispatch, but a worker only picked it up {$since}s after dispatch."
            : "{$name} was not retried: its retryUntil() allowed {$window}s from dispatch, but a worker only picked up attempt {$attempt} {$since}s after dispatch.";

        return tap(new static($message, 0, $exception), function ($e) use ($job, $retryUntil, $window, $since, $now, $attempt) {
            $e->job = $job;

            $e->details = [
                'reason' => 'retry_until_expired',
                'retry_until' => (int) $retryUntil,
                'retry_window_seconds' => $window,
                'seconds_since_dispatch' => $since,
                'late_by_seconds' => $now - (int) $retryUntil,
                'attempt' => $attempt,
                'never_ran' => $attempt <= 1,
            ];
        });
    }

    /**
     * Get the details of the expired retry window.
     *
     * @return array
     */
    public function context()
    {
        return $this->details;
    }

    /**
     * Get the string representation of the exception, using the trace of the original failure.
     *
     * @return string
     */
    public function __toString(): string
    {
        $previous = $this->getPrevious() ?? $this;

        return static::class.": {$this->getMessage()} in {$previous->getFile()}:{$previous->getLine()}\n"
            ."Stack trace:\n{$previous->getTraceAsString()}";
    }
}
