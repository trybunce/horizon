<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Alerts\Thresholds;
use Laravel\Horizon\WaitTimeCalculator;

class QueueNotDraining extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'queue_not_draining';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['for' => 300, 'threshold' => 900, 'window' => 600, 'queues' => []];
    }

    /**
     * Fire for each pool whose backlog grew over the window while its time to clear rose past the threshold.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $pools = $this->fleet()->pools();
        $window = (int) $this->setting('window', 600);

        $now = [];

        foreach ($pools as $key => $pool) {
            $now[$key.'|backlog'] = collect($pool['queues'])->sum(fn ($queue) => $this->fleet()->ready($pool['connection'], $queue));
            $now[$key.'|clear'] = app(WaitTimeCalculator::class)->calculateTimeToClear($pool['connection'], $pool['name'], $pool['processes']);
        }

        if (is_null($before = $this->counters()->compare('queue_not_draining', $now, $window, $this->now()))) {
            return [];
        }

        $alerts = [];

        foreach ($pools as $key => $pool) {
            $threshold = Thresholds::forQueues(
                (array) $this->setting('queues', []), $pool['connection'], $pool['queues'], [$pool['name']], $this->setting('threshold', 900)
            );

            [$backlog, $clear] = [$now[$key.'|backlog'], $now[$key.'|clear']];

            if (is_null($threshold) || $pool['paused'] || ! isset($before[$key.'|backlog'], $before[$key.'|clear']) ||
                $backlog <= $before[$key.'|backlog'] || $clear < $threshold || $clear <= $before[$key.'|clear']) {
                continue;
            }

            $alerts[] = $this->alert(
                $key, "Queue {$key} is not draining",
                "The backlog of [{$pool['name']}] grew from {$before[$key.'|backlog']} to {$backlog} jobs over the last {$this->seconds($window)} and would now take {$this->seconds($clear)} to clear, over the {$this->seconds($threshold)} threshold.",
                ['connection' => $pool['connection'], 'queue' => $pool['name'], 'backlog' => $backlog, 'time_to_clear' => (int) $clear, 'threshold' => $threshold, 'processes' => $pool['processes']],
                $this->dashboardUrl('dashboard')
            );
        }

        return $alerts;
    }
}
