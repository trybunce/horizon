<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Alerts\Thresholds;
use Laravel\Horizon\WaitTimeCalculator;

class QueueWait extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'queue_wait';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['for' => 60, 'threshold' => 60, 'queues' => []];
    }

    /**
     * Fire for each queue whose oldest job has waited longer than the queue's threshold.
     *
     * Paused queues and pools are left to the queue_paused check.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $alerts = [];

        foreach ($this->fleet()->queues() as $key => $queue) {
            if ($queue['paused'] || is_null($threshold = $this->thresholdFor($queue['connection'], $queue['queue'], $queue['pools']))) {
                continue;
            }

            $wait = app(WaitTimeCalculator::class)->actualWaitFor($queue['connection'], $queue['queue']);

            if (is_null($wait) || $wait <= $threshold || $this->fleet()->queuePaused($queue['connection'], $queue['queue'])) {
                continue;
            }

            $alerts[] = $this->alert(
                $key, "Jobs wait too long on {$key}",
                "The oldest job on the [{$queue['queue']}] queue has waited {$this->seconds(round($wait))}, longer than its threshold of {$this->seconds($threshold)}.",
                ['connection' => $queue['connection'], 'queue' => $queue['queue'], 'wait' => (int) round($wait), 'threshold' => $threshold],
                $this->dashboardUrl('queues/'.rawurlencode($queue['queue']).'/pending')
            );
        }

        return $alerts;
    }

    /**
     * Determine if the check covers any queue of the given pool, so Horizon's own long wait notification can stand down.
     *
     * @param  string  $connection
     * @param  string  $pool
     * @return bool
     */
    public function covers($connection, $pool)
    {
        foreach (explode(',', $pool) as $queue) {
            if (! is_null($this->thresholdFor($connection, $queue, [$pool]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the threshold of a queue in seconds, or null when it is turned off.
     *
     * The "queues" overrides win over "horizon.waits", which are read by pool key exactly like
     * Horizon's LongWaitDetected: a supervisor that does not balance its queues "high" and
     * "default" works them in the pool "redis:high,default".
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  array<int, string>  $pools
     * @return int|float|null
     */
    public function thresholdFor($connection, $queue, array $pools)
    {
        return Thresholds::forQueues(
            (array) $this->setting('queues', []), $connection, [$queue], $pools, $this->setting('threshold', 60),
            array_map(fn ($pool) => config("horizon.waits.{$connection}:{$pool}"), $pools)
        );
    }
}
