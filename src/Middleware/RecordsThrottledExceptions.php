<?php

namespace Laravel\Horizon\Middleware;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Queue\Jobs\RedisJob;
use Laravel\Horizon\Listeners\RecordAttemptException;
use Throwable;

trait RecordsThrottledExceptions
{
    use RecordsOutcomes;

    /**
     * Process the job.
     *
     * @param  mixed  $job
     * @param  callable  $next
     * @return mixed
     *
     * @throws \Throwable
     */
    public function handle($job, $next)
    {
        $ran = false;
        $caught = null;

        $this->expectRelease($job, 'exceptions_throttled');

        $result = parent::handle($job, function ($job) use ($next, &$ran, &$caught) {
            $ran = true;

            $this->forgetRelease($job);

            try {
                return $next($job);
            } catch (Throwable $e) {
                $caught = $e;

                $this->expectRelease($job, 'throttled_exception', [
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                    'location' => $e->getFile().':'.$e->getLine(),
                ]);

                throw $e;
            }
        });

        $this->recordOutcome($job, $ran, $caught);

        return $result;
    }

    /**
     * Record what the throttle did with the job.
     *
     * @param  mixed  $job
     * @param  bool  $ran
     * @param  \Throwable|null  $caught
     * @return void
     */
    protected function recordOutcome($job, $ran, ?Throwable $caught)
    {
        $outcome = $this->outcome($job);

        if ($ran && ! $caught) {
            return;
        }

        if ($caught) {
            $this->countOutcome('throttle', $this->throttleName($job), $job, 'exceptions', $this->throttleConfig(), $caught);

            if ($outcome === 'released' && ($queueJob = $this->queueJob($job)) instanceof RedisJob) {
                rescue(fn () => Container::getInstance()->make(RecordAttemptException::class)->caught(
                    $queueJob, $caught, 'throttled_exception'
                ), report: false);
            }
        }

        if ($outcome === 'released') {
            $this->countOutcome('throttle', $this->throttleName($job), $job, 'released', $this->throttleConfig());
        } elseif ($outcome === 'deleted' && $caught) {
            $this->countOutcome('throttle', $this->throttleName($job), $job, 'dropped', $this->throttleConfig());

            $this->logDropped(
                $job, 'job.throttled_exception_deleted',
                'was deleted by its exception throttle after throwing '.get_class($caught),
                [
                    'exception' => get_class($caught),
                    'message' => $caught->getMessage(),
                    'location' => $caught->getFile().':'.$caught->getLine(),
                ]
            );
        }
    }

    /**
     * Get the name the throttle is counted under.
     *
     * @param  mixed  $job
     * @return string
     */
    protected function throttleName($job)
    {
        return $this->key ?: $this->jobName($job);
    }

    /**
     * Get the configuration of the throttle.
     *
     * @return array
     */
    protected function throttleConfig()
    {
        return [
            'limit' => $this->maxAttempts,
            'window' => $this->throttleWindow(),
            'release_after' => $this->retryAfterMinutes instanceof Closure ? null : $this->retryAfterMinutes * 60,
            'by_job' => $this->byJob,
        ];
    }

    /**
     * Get the number of seconds the throttle counts exceptions for.
     *
     * Laravel 10 counts them in minutes.
     *
     * @return int
     */
    protected function throttleWindow()
    {
        if (property_exists($this, 'decaySeconds')) {
            return $this->decaySeconds;
        }

        return $this->decayMinutes * 60; // @phpstan-ignore-line
    }
}
