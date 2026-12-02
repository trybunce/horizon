<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Contracts\MetricsRepository;

class QueueStalled extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'queue_stalled';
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
        return ['for' => 300, 'window' => 60];
    }

    /**
     * Get why the check can not run, if it can not.
     *
     * @return string|null
     */
    public function unavailable()
    {
        return method_exists(app(MetricsRepository::class), 'totalsForQueue')
            ? null
            : 'The metrics repository does not keep the running totals of each queue.';
    }

    /**
     * Fire for each pool with waiting jobs and workers where no job finished over the window.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $metrics = app(MetricsRepository::class);
        $pools = $this->fleet()->pools();
        $window = (int) $this->setting('window', 60);

        $finished = $this->counters()->growth('queue_stalled', array_map(fn ($pool) => collect($pool['queues'])->sum(function ($queue) use ($metrics) {
            $totals = $metrics->totalsForQueue($queue);

            return $totals['processed'] + $totals['failed'];
        }), $pools), $window, $this->now(), full: true);

        $alerts = [];

        foreach ($pools as $key => $pool) {
            if ($pool['processes'] < 1 || $pool['paused'] || ($finished[$key] ?? null) !== 0 ||
                $this->fleet()->queuePaused($pool['connection'], $pool['name'])) {
                continue;
            }

            $waiting = collect($pool['queues'])->sum(fn ($queue) => $this->fleet()->ready($pool['connection'], $queue));

            if ($waiting > 0) {
                $alerts[] = $this->alert(
                    $key, "Queue {$key} is stalled",
                    "{$waiting} jobs wait on [{$pool['name']}] and {$pool['processes']} workers are assigned, but no job finished in the last {$this->seconds($window)}.",
                    ['connection' => $pool['connection'], 'queue' => $pool['name'], 'waiting' => $waiting, 'processes' => $pool['processes'], 'window' => $window],
                    $this->dashboardUrl('dashboard')
                );
            }
        }

        return $alerts;
    }
}
