<?php

namespace Laravel\Horizon\Middleware;

trait RecordsRateLimits
{
    use RecordsOutcomes;

    /**
     * The limits applied to the current job.
     *
     * @var array
     */
    protected $appliedLimits = [];

    /**
     * Process the job.
     *
     * @param  mixed  $job
     * @param  callable  $next
     * @return mixed
     */
    public function handle($job, $next)
    {
        $ran = false;

        $this->appliedLimits = [];

        $this->expectRelease($job, 'rate_limited');

        $result = parent::handle($job, function ($job) use ($next, &$ran) {
            $ran = true;

            $this->forgetRelease($job);

            return $next($job);
        });

        if (! $ran) {
            $this->recordHeldBack($job);
        }

        return $result;
    }

    /**
     * Handle a rate limited job.
     *
     * @param  mixed  $job
     * @param  callable  $next
     * @param  array  $limits
     * @return mixed
     */
    protected function handleJob($job, $next, array $limits)
    {
        $this->appliedLimits = $limits;

        return parent::handleJob($job, $next, $limits);
    }

    /**
     * Record a job that the rate limit did not let run.
     *
     * @param  mixed  $job
     * @return void
     */
    protected function recordHeldBack($job)
    {
        $outcome = $this->outcome($job);

        if ($outcome !== 'released' && $outcome !== null) {
            return;
        }

        $limit = $this->appliedLimits[0] ?? null;

        // Laravel 10 counts the window in minutes, and only Laravel 12.13+ lets the release delay be set...
        $config = [
            'limit' => $limit->maxAttempts ?? null,
            'window' => $limit->decaySeconds ?? (isset($limit->decayMinutes) ? $limit->decayMinutes * 60 : null),
            'release_after' => $this->seconds($this->releaseAfter ?? null),
        ];

        if ($outcome === 'released') {
            $this->countOutcome('rate_limited', $this->limiterName, $job, 'released', $config);

            return;
        }

        $this->countOutcome('rate_limited', $this->limiterName, $job, 'dropped', $config);

        $this->logDropped(
            $job, 'job.rate_limited_dropped',
            "was dropped by the [{$this->limiterName}] rate limit, which does not release jobs",
            ['limiter' => $this->limiterName]
        );
    }
}
