<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Alerts\Thresholds;
use Laravel\Horizon\Locks\LockStats;

class LimiterDrop extends Check
{
    /**
     * The kinds of limit a "groups" key may start with, and the kind they name.
     *
     * @var array<string, string>
     */
    const KINDS = [
        'rate_limiter' => 'rate_limited',
        'rate_limited' => 'rate_limited',
        'throttle' => 'throttle',
        'throttles_exceptions' => 'throttle',
        'overlap' => 'overlap',
        'without_overlapping' => 'overlap',
    ];

    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'limiter_drop';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['threshold' => 10, 'window' => 3600, 'circuit_open' => 0, 'groups' => []];
    }

    /**
     * Get why the check can not run, if it can not.
     *
     * @return string|null
     */
    public function unavailable()
    {
        return config('horizon.lock_insights', true)
            ? null
            : 'Lock insights are off (horizon.lock_insights), so the outcomes of the job middleware are not counted.';
    }

    /**
     * Fire for each limiter of Horizon's drop-in middleware that dropped too many jobs over the window.
     *
     * Dropped jobs were deleted without running: by a rate limit or overlap guard that does not
     * release them, or by deleteWhen of an exception throttle. When "circuit_open" is set, an
     * exception throttle whose open circuit held back that many jobs fires too.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $stats = app(LockStats::class);
        $window = (int) $this->setting('window', 3600);

        $limiters = collect($stats->limits($stats->totals($window)))->groupBy(fn ($limit) => $limit['type'].':'.$limit['name']);

        $alerts = [];

        foreach ($limiters as $key => $limits) {
            [$type, $name] = explode(':', $key, 2);

            $jobs = $limits->pluck('job')->unique()->values()->all();
            $dropped = (int) $limits->sum('dropped');

            if ($dropped > 0 && ! is_null($threshold = $this->thresholdFor($type, $name, $jobs)) && $dropped >= $threshold) {
                $alerts[] = $this->alert(
                    $key, "The {$name} limiter dropped {$dropped} jobs",
                    "Horizon's {$this->kindName($type)} [{$name}] deleted {$dropped} jobs without running them in the last {$this->seconds($window)}.",
                    ['kind' => $type, 'limiter' => $name, 'dropped' => $dropped, 'jobs' => $jobs, 'threshold' => $threshold, 'window' => $window],
                    $this->dashboardUrl('locks')
                );
            }

            // Released jobs that did not throw were held back by the open circuit...
            $heldBack = (int) $limits->sum(fn ($limit) => max(0, $limit['released'] - max(0, $limit['exceptions'] - $limit['dropped'])));

            if ($type === 'throttle' && ($circuit = (int) $this->setting('circuit_open', 0)) > 0 && $heldBack >= $circuit) {
                $alerts[] = $this->alert(
                    'circuit:'.$name, "The {$name} circuit is open",
                    "The exception throttle [{$name}] held back {$heldBack} jobs without running them in the last {$this->seconds($window)}, as the jobs it guards kept failing.",
                    ['limiter' => $name, 'held_back' => $heldBack, 'jobs' => $jobs, 'threshold' => $circuit, 'window' => $window],
                    $this->dashboardUrl('locks')
                );
            }
        }

        return $alerts;
    }

    /**
     * Get the threshold of a limiter from the "groups" overrides, or null when it is turned off.
     *
     * An entry for the limiter with its kind, such as "rate_limiter:uploads", beats one for
     * the limiter's name, which beats entries for the job classes it limited.
     *
     * @param  string  $type
     * @param  string  $name
     * @param  array<int, string>  $jobs
     * @return int|float|null
     */
    protected function thresholdFor($type, $name, array $jobs)
    {
        $kinded = [];
        $plain = [];

        foreach ((array) $this->setting('groups', []) as $key => $value) {
            [$kind, $rest] = array_pad(explode(':', (string) $key, 2), 2, null);

            if (! is_null($rest) && isset(static::KINDS[$kind])) {
                if (static::KINDS[$kind] === $type && $rest === $name) {
                    $kinded[$key] = $value;
                }
            } else {
                $plain[$key] = $value;
            }
        }

        foreach ([$kinded, array_intersect_key($plain, [$name => true]), array_intersect_key($plain, array_flip($jobs))] as $entries) {
            if (! empty($entries = array_filter($entries, 'is_numeric'))) {
                return Thresholds::lowest(array_values($entries));
            }
        }

        return $this->setting('threshold', 10);
    }

    /**
     * Get the name of a kind of limit.
     *
     * @param  string  $type
     * @return string
     */
    protected function kindName($type)
    {
        return match ($type) {
            'rate_limited' => 'rate limit',
            'throttle' => 'exception throttle',
            'overlap' => 'overlap guard',
            default => $type,
        };
    }
}
