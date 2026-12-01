<?php

namespace Laravel\Horizon\Alerts;

class ConfigurationWarnings
{
    /**
     * The settings of a check that must be numbers.
     *
     * @var array<int, string>
     */
    const NUMBERS = ['for', 'threshold', 'window', 'cooldown', 'min_jobs', 'circuit_open'];

    /**
     * The settings of a check that hold numeric overrides.
     *
     * @var array<int, string>
     */
    const OVERRIDES = ['queues', 'jobs', 'groups'];

    /**
     * The checks whose "queues" overrides name queues or pools.
     *
     * @var array<int, string>
     */
    const QUEUE_OVERRIDES = ['queue_wait', 'queue_not_draining', 'failure_rate'];

    /**
     * The alert notifier instance.
     *
     * @var \Laravel\Horizon\Alerts\AlertNotifier
     */
    public $notifier;

    /**
     * The fleet inspector.
     *
     * @var \Laravel\Horizon\Alerts\Fleet
     */
    public $fleet;

    /**
     * Create a new instance.
     *
     * @param  \Laravel\Horizon\Alerts\AlertNotifier  $notifier
     * @param  \Laravel\Horizon\Alerts\Fleet  $fleet
     * @return void
     */
    public function __construct(AlertNotifier $notifier, Fleet $fleet)
    {
        $this->notifier = $notifier;
        $this->fleet = $fleet;
    }

    /**
     * Get the warnings about alert settings that do nothing or not what they seem to.
     *
     * @return array<int, string>
     */
    public function all()
    {
        $pools = $this->fleet->pools();

        return array_merge($this->routes(), $this->numbers(), $this->overrides($pools), $this->waits($pools));
    }

    /**
     * Warn about severity routes naming channels without a destination.
     *
     * @return array<int, string>
     */
    protected function routes()
    {
        $warnings = [];
        $destinations = $this->notifier->destinations();

        foreach ((array) config('horizon.alerts.routes', []) as $severity => $channels) {
            if (! in_array($severity, Alert::SEVERITIES, true)) {
                $warnings[] = "The route [{$severity}] is not a severity: use critical, warning or info.";

                continue;
            }

            foreach ((array) $channels as $channel) {
                if (! array_key_exists($channel, AlertNotifier::CHANNELS)) {
                    $warnings[] = "The [{$severity}] route names [{$channel}], which is not a channel.";
                } elseif (! isset($destinations[$channel])) {
                    $warnings[] = "The [{$severity}] route names [{$channel}], which has no destination.";
                }
            }

            if (empty($this->notifier->channelsFor($severity))) {
                $warnings[] = "Alerts of severity [{$severity}] go nowhere.";
            }
        }

        return $warnings;
    }

    /**
     * Warn about settings and overrides that are not numbers.
     *
     * @return array<int, string>
     */
    protected function numbers()
    {
        $warnings = [];

        foreach ((array) config('horizon.alerts.checks', []) as $slug => $settings) {
            foreach ((array) $settings as $key => $value) {
                if (in_array($key, static::NUMBERS, true) && ! is_null($value) && ! is_numeric($value)) {
                    $warnings[] = "[{$slug}.{$key}] is not a number.";
                }

                if (in_array($key, static::OVERRIDES, true)) {
                    foreach ((array) $value as $entry => $number) {
                        if (! is_numeric($number)) {
                            $warnings[] = "[{$slug}.{$key}.{$entry}] is not a number.";
                        }
                    }
                }
            }
        }

        foreach ((array) config('horizon.waits', []) as $key => $value) {
            if (! is_numeric($value)) {
                $warnings[] = "[waits.{$key}] is not a number.";
            }
        }

        return $warnings;
    }

    /**
     * Warn about "queues" overrides naming no queue or pool the fleet runs.
     *
     * @param  array  $pools
     * @return array<int, string>
     */
    protected function overrides(array $pools)
    {
        if (empty($pools)) {
            return [];
        }

        $names = collect($pools)->flatMap(fn ($pool, $key) => [
            $key, $pool['name'], ...$pool['queues'], ...array_map(fn ($queue) => $pool['connection'].':'.$queue, $pool['queues']),
        ])->unique()->all();

        $warnings = [];

        foreach (static::QUEUE_OVERRIDES as $slug) {
            foreach (array_keys((array) config("horizon.alerts.checks.{$slug}.queues", [])) as $entry) {
                if (! in_array((string) $entry, $names, true)) {
                    $warnings[] = "[{$slug}.queues.{$entry}] names no running queue or pool.";
                }
            }
        }

        return $warnings;
    }

    /**
     * Warn about "waits" entries naming a running queue by something other than its pool key.
     *
     * @param  array  $pools
     * @return array<int, string>
     */
    protected function waits(array $pools)
    {
        $queues = $this->fleet->queues();

        $warnings = [];

        foreach (array_keys((array) config('horizon.waits', [])) as $key) {
            if (isset($pools[$key]) || ! isset($queues[$key])) {
                continue;
            }

            $poolKeys = array_map(fn ($pool) => $queues[$key]['connection'].':'.$pool, $queues[$key]['pools']);

            $warnings[] = "[waits.{$key}] names a queue that runs in the pool [".implode('], [', $poolKeys).'], but waits are read by pool key, so it is ignored.';
        }

        return $warnings;
    }
}
