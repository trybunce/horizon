<?php

namespace Laravel\Horizon;

use Illuminate\Queue\Worker;

class RestartReasons
{
    /**
     * The worker exceeded its memory limit.
     */
    const MEMORY = 'memory';

    /**
     * A job ran longer than its timeout, so the worker was killed.
     */
    const TIMED_OUT = 'timed_out';

    /**
     * The worker processed its maximum number of jobs.
     */
    const MAX_JOBS = 'max_jobs';

    /**
     * The worker ran for its maximum time.
     */
    const MAX_TIME = 'max_time';

    /**
     * The worker exited without a reason, such as a fatal error or an external kill.
     */
    const CRASHED = 'crashed';

    /**
     * Get all of the reasons.
     *
     * @return array<int, string>
     */
    public static function all()
    {
        return [static::MEMORY, static::TIMED_OUT, static::MAX_JOBS, static::MAX_TIME, static::CRASHED];
    }

    /**
     * Get the reason a worker process exited, or null if it was stopped on purpose.
     *
     * The reason the worker reported when it stopped comes first (Laravel 12.59+). Older versions
     * only report the status the worker meant to exit with, which survives the SIGKILL a timed
     * out worker sends itself. Without a report, the exit code is all there is.
     *
     * @param  int|null  $exitCode
     * @param  array{status?: int, reason?: string|null}|null  $report
     * @return string|null
     */
    public static function classify($exitCode, $report = null)
    {
        if (! is_null($report['reason'] ?? null)) {
            return static::fromStopReason($report['reason']);
        }

        if (is_array($report) && isset($report['status'])) {
            return (int) $report['status'] === Worker::EXIT_ERROR
                ? static::TIMED_OUT
                : static::fromExitCode((int) $report['status']);
        }

        return static::fromExitCode($exitCode);
    }

    /**
     * Get the restart reason of the given worker stop reason.
     *
     * Workers that were interrupted, told to restart or ran out of work stopped on purpose.
     * A lost connection is not a reason of its own, so it counts as a crash.
     *
     * @param  string  $reason
     * @return string|null
     */
    protected static function fromStopReason($reason)
    {
        return match ($reason) {
            'memory' => static::MEMORY,
            'timed_out' => static::TIMED_OUT,
            'max_jobs' => static::MAX_JOBS,
            'max_time' => static::MAX_TIME,
            'lost_connection' => static::CRASHED,
            default => null,
        };
    }

    /**
     * Get the restart reason of the given exit code.
     *
     * @param  int|null  $exitCode
     * @return string|null
     */
    protected static function fromExitCode($exitCode)
    {
        $timedOutExitCode = property_exists(Worker::class, 'timedOutExitCode') ? Worker::$timedOutExitCode : null;

        return match (true) {
            $exitCode === Worker::EXIT_SUCCESS => null,
            $exitCode === (Worker::$memoryExceededExitCode ?? Worker::EXIT_MEMORY_LIMIT) => static::MEMORY,
            ! is_null($timedOutExitCode) && $exitCode === $timedOutExitCode => static::TIMED_OUT,
            default => static::CRASHED,
        };
    }
}
