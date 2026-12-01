<?php

namespace Laravel\Horizon\Alerts\Checks;

class ReservationExpired extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'reservation_expired';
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
        return ['threshold' => 1, 'window' => 900];
    }

    /**
     * Fire once per queue for jobs still reserved when "retry_after" ran out, which were put back and may run twice.
     *
     * Jobs stopped from the dashboard are not recorded. A job whose timeout is below retry_after
     * timed out first, so while the job_timeout check runs, it is left to that check.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $window = (int) $this->setting('window', 900);

        return collect($this->events()->since($this->slug(), $window))
            ->groupBy(fn ($event) => $event['connection'].':'.$event['queue'])
            ->map(fn ($events, $key) => $this->alertFor($key, $events->all(), $window))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Make the alert of a queue, unless too few of its expired reservations need one.
     *
     * @param  string  $key
     * @param  array<int, array>  $events
     * @param  int  $window
     * @return \Laravel\Horizon\Alerts\Alert|null
     */
    protected function alertFor($key, array $events, $window)
    {
        [$connection, $queue] = array_pad(explode(':', $key, 2), 2, '');

        $retryAfter = config("queue.connections.{$connection}.retry_after");
        $retryAfter = is_numeric($retryAfter) ? (int) $retryAfter : null;
        $supervisorTimeout = $this->fleet()->supervisorTimeoutFor($connection, $queue);
        $leftToJobTimeout = (bool) config('horizon.alerts.checks.job_timeout.enabled', true);

        $expired = [];

        foreach ($events as $event) {
            $timeout = $event['timeout'] ?? $supervisorTimeout;

            if (! is_null($retryAfter) && ! is_null($timeout) && $timeout > 0 && $timeout < $retryAfter && $leftToJobTimeout) {
                continue;
            }

            $tooLong = ! is_null($retryAfter) && ! is_null($timeout) && ($timeout === 0 || $timeout >= $retryAfter);

            $expired[] = $event + ['cause' => $tooLong ? (isset($event['timeout']) ? 'job' : 'supervisor') : null];
        }

        if (count($expired) < max(1, (int) $this->setting('threshold', 1))) {
            return null;
        }

        $causes = array_column($expired, 'cause');
        $cause = in_array('job', $causes, true) ? 'job' : (in_array('supervisor', $causes, true) ? 'supervisor' : null);

        $explanation = match ($cause) {
            'job' => (function () use ($expired, $retryAfter) {
                $event = collect($expired)->firstWhere('cause', 'job');

                return $event['timeout'] === 0
                    ? "{$event['job']} has no timeout, so it is never stopped before retry_after ({$retryAfter}s)."
                    : "{$event['job']} has a timeout of {$event['timeout']}s, at or above retry_after ({$retryAfter}s).";
            })(),
            'supervisor' => "Jobs without a timeout of their own use the timeout of the supervisor serving it ({$supervisorTimeout}s), which is at or above retry_after ({$retryAfter}s).",
            default => 'Their workers may have died or been killed while running them.',
        };

        $count = count($expired);

        return $this->alert(
            $key, "{$count} jobs on {$key} may run twice",
            "{$count} jobs were still reserved when retry_after".(is_null($retryAfter) ? '' : " ({$retryAfter}s)")." ran out in the last {$this->seconds($window)} and were put back on [{$queue}], so they may run twice. {$explanation}",
            [
                'connection' => $connection,
                'queue' => $queue,
                'jobs' => $count,
                'classes' => array_values(array_unique(array_column($expired, 'job'))),
                'retry_after' => $retryAfter,
                'timeout' => $cause,
            ],
            $this->dashboardUrl('queues/'.rawurlencode($queue).'/pending')
        );
    }
}
