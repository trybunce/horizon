<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Alerts\Thresholds;
use Laravel\Horizon\Contracts\MetricsRepository;

class JobTimeout extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'job_timeout';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['threshold' => 5, 'window' => 600, 'jobs' => []];
    }

    /**
     * Get why the check can not run, if it can not.
     *
     * @return string|null
     */
    public function unavailable()
    {
        return method_exists(app(MetricsRepository::class), 'totalsForJob')
            ? null
            : 'The metrics repository does not keep running totals of timed out jobs.';
    }

    /**
     * Fire for each job class that timed out too often over the window.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $metrics = app(MetricsRepository::class);
        $window = (int) $this->setting('window', 600);

        $totals = collect($metrics->measuredJobs())
            ->mapWithKeys(fn ($job) => [$job => $metrics->totalsForJob($job)['timed_out']])
            ->all();

        return collect($this->counters()->growth($this->slug(), $totals, $window, $this->now()))
            ->map(fn ($timeouts) => (int) $timeouts)
            ->filter(function ($timeouts, $job) {
                $threshold = Thresholds::forNames((array) $this->setting('jobs', []), [$job], $this->setting('threshold', 5));

                return $timeouts > 0 && ! is_null($threshold) && $timeouts >= $threshold;
            })
            ->map(fn ($timeouts, $job) => $this->alert(
                $job, "{$job} keeps timing out",
                "{$timeouts} runs of [{$job}] ran longer than their timeout and were killed in the last {$this->seconds($window)}.",
                ['job' => $job, 'timeouts' => $timeouts, 'window' => $window],
                $this->dashboardUrl('metrics/jobs/'.rawurlencode($job))
            ))
            ->values()
            ->all();
    }
}
