<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Alerts\Thresholds;
use Laravel\Horizon\Contracts\MetricsRepository;

class FailureRate extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'failure_rate';
    }

    /**
     * Get the severity of the check's alerts when the configuration does not set one.
     *
     * @return string
     */
    public function defaultSeverity()
    {
        return 'critical';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['threshold' => 10, 'window' => 300, 'per' => 'queue', 'mode' => 'count', 'min_jobs' => 20, 'queues' => [], 'jobs' => []];
    }

    /**
     * Get why the check can not run, if it can not.
     *
     * @return string|null
     */
    public function unavailable()
    {
        return method_exists(app(MetricsRepository::class), 'totalsForQueue') && method_exists(app(MetricsRepository::class), 'totalsForJob')
            ? null
            : 'The metrics repository does not keep running totals of failed jobs.';
    }

    /**
     * Fire for each queue, or job class, with too many failures over the window.
     *
     * In "count" mode the threshold is a number of failures. In "percent" mode it is the share
     * of failed jobs, once at least "min_jobs" jobs finished or failed in the window.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $perJob = $this->setting('per') === 'job';
        $percent = $this->setting('mode') === 'percent';
        $window = (int) $this->setting('window', 300);

        $metrics = app(MetricsRepository::class);

        $totals = [];

        foreach ($perJob ? $metrics->measuredJobs() : $metrics->measuredQueues() as $name) {
            $measured = $perJob ? $metrics->totalsForJob($name) : $metrics->totalsForQueue($name);

            $totals[$name.'|failed'] = $measured['failed'];
            $totals[$name.'|processed'] = $measured['processed'];
        }

        $growth = $this->counters()->growth('failure_rate:'.($perJob ? 'job' : 'queue'), $totals, $window, $this->now());

        $alerts = [];

        foreach (array_unique(array_map(fn ($key) => substr($key, 0, strrpos($key, '|')), array_keys($totals))) as $name) {
            $failed = (int) ($growth[$name.'|failed'] ?? 0);
            $jobs = $failed + (int) ($growth[$name.'|processed'] ?? 0);

            if ($failed === 0 || is_null($threshold = $this->thresholdFor($name, $perJob))) {
                continue;
            }

            $share = $jobs > 0 ? round($failed / $jobs * 100, 1) : 0.0;

            if ($percent ? ($jobs < (int) $this->setting('min_jobs', 20) || $share < $threshold) : $failed < $threshold) {
                continue;
            }

            $subject = $perJob ? "job {$name}" : "the [{$name}] queue";

            $alerts[] = $this->alert(
                ($perJob ? 'job:' : 'queue:').$name,
                $percent ? "{$share}% of jobs fail on ".($perJob ? $name : $name.' queue') : "{$failed} failed jobs on ".($perJob ? $name : $name.' queue'),
                "{$failed} of {$jobs} jobs of {$subject} failed in the last {$this->seconds($window)}, at or over the threshold of ".($percent ? "{$threshold}%." : "{$threshold}."),
                [($perJob ? 'job' : 'queue') => $name, 'failed' => $failed, 'jobs' => $jobs, 'percent' => $share, 'threshold' => $threshold, 'window' => $window],
                $this->dashboardUrl('failed')
            );
        }

        return $alerts;
    }

    /**
     * Get the threshold of a queue or job class, or null when it is turned off.
     *
     * @param  string  $name
     * @param  bool  $perJob
     * @return int|float|null
     */
    protected function thresholdFor($name, $perJob)
    {
        if ($perJob) {
            return Thresholds::forNames((array) $this->setting('jobs', []), [$name], $this->setting('threshold', 10));
        }

        // The metrics know a queue by its name only, so an entry for the queue on any connection applies...
        $overrides = collect((array) $this->setting('queues', []))->filter(
            fn ($value, $key) => $key === $name || (str_contains((string) $key, ':') && explode(':', (string) $key, 2)[1] === $name)
        )->values()->all();

        return empty($overrides) ? $this->setting('threshold', 10) : Thresholds::forNames($overrides, array_keys($overrides), null);
    }
}
