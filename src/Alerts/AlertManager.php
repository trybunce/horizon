<?php

namespace Laravel\Horizon\Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Laravel\Horizon\Alerts\Checks\Check;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Lock;
use RuntimeException;
use Throwable;

class AlertManager
{
    /**
     * The checks that ship with Horizon.
     *
     * @var array<int, class-string<\Laravel\Horizon\Alerts\Checks\Check>>
     */
    public static $checks = [
        Checks\HorizonDown::class,
        Checks\QueueWait::class,
        Checks\QueueStalled::class,
        Checks\QueueNotDraining::class,
        Checks\QueuePaused::class,
        Checks\FailureRate::class,
        Checks\FailureGroupNew::class,
        Checks\Misconfiguration::class,
        Checks\UnservedQueue::class,
        Checks\SupervisorOutOfMemory::class,
        Checks\MasterOutOfMemory::class,
        Checks\ProcessLaunchFailed::class,
        Checks\WorkerCrashLoop::class,
        Checks\MemoryRestarts::class,
        Checks\JobTimeout::class,
        Checks\ReservationExpired::class,
        Checks\StrandedLock::class,
        Checks\LimiterDrop::class,
        Checks\RedisMemoryHigh::class,
        Checks\RedisEvictionPolicy::class,
        Checks\LargePayloads::class,
    ];

    /**
     * The number of seconds an undelivered recovery is retried before it is given up.
     *
     * @var int
     */
    const RECOVERY_RETRIES_FOR = 3600;

    /**
     * The alert repository instance.
     *
     * @var \Laravel\Horizon\Alerts\AlertRepository
     */
    public $alerts;

    /**
     * The alert notifier instance.
     *
     * @var \Laravel\Horizon\Alerts\AlertNotifier
     */
    public $notifier;

    /**
     * The lock manager instance.
     *
     * @var \Laravel\Horizon\Lock
     */
    public $lock;

    /**
     * Create a new alert manager instance.
     *
     * @param  \Laravel\Horizon\Alerts\AlertRepository  $alerts
     * @param  \Laravel\Horizon\Alerts\AlertNotifier  $notifier
     * @param  \Laravel\Horizon\Lock  $lock
     * @return void
     */
    public function __construct(AlertRepository $alerts, AlertNotifier $notifier, Lock $lock)
    {
        $this->alerts = $alerts;
        $this->notifier = $notifier;
        $this->lock = $lock;
    }

    /**
     * Determine if alerts are enabled.
     *
     * A configuration without an "alerts" block or without its "enabled" flag has them off.
     *
     * @return bool
     */
    public static function enabled()
    {
        return (bool) config('horizon.alerts.enabled', false);
    }

    /**
     * Determine if job repositories should record the queues jobs are pushed to.
     *
     * The unserved_queue check reads them, and memory_restarts names the jobs of a queue with them.
     *
     * @return bool
     */
    public static function recordsPushedQueues()
    {
        return static::enabled() && (
            config('horizon.alerts.checks.unserved_queue.enabled', true) ||
            config('horizon.alerts.checks.memory_restarts.enabled', true)
        );
    }

    /**
     * Determine if the queue_wait check covers the given pool, so Horizon's own long wait notification stands down.
     *
     * @param  string  $connection
     * @param  string  $pool
     * @return bool
     */
    public function coversLongWait($connection, $pool)
    {
        if (! static::enabled()) {
            return false;
        }

        $check = $this->checks()['queue_wait'] ?? null;

        return $check instanceof Checks\QueueWait && $check->setting('enabled') && $check->covers($connection, $pool);
    }

    /**
     * Get the number of seconds between two runs of the checks across the fleet.
     *
     * @return int
     */
    public function interval()
    {
        return max(1, (int) config('horizon.alerts.interval', 60));
    }

    /**
     * Get every check, built-in and custom, with its effective settings, keyed by slug.
     *
     * @return array<string, \Laravel\Horizon\Alerts\Checks\Check>
     */
    public function checks()
    {
        $checks = [];

        foreach (array_unique(array_merge(static::$checks, Horizon::$alertChecks)) as $class) {
            $check = app($class);

            $checks[$check->slug()] = $check->configure($this->settingsFor($check));
        }

        return $checks;
    }

    /**
     * Get the effective settings of the given check.
     *
     * Every check accepts enabled, for, threshold, window, severity and cooldown, and may have more.
     *
     * @param  \Laravel\Horizon\Alerts\Checks\Check  $check
     * @return array
     */
    public function settingsFor(Check $check)
    {
        $config = config('horizon.alerts.checks.'.$check->slug());

        $defaults = array_merge([
            'enabled' => true,
            'for' => 0,
            'threshold' => null,
            'window' => null,
            'severity' => $check->defaultSeverity(),
            'cooldown' => is_numeric($cooldown = config('horizon.alerts.cooldown', 900)) ? max(0, $cooldown + 0) : 900,
        ], $check->defaults());

        $settings = array_merge($defaults, is_array($config) ? $config : []);

        foreach (['for', 'threshold', 'window', 'cooldown'] as $key) {
            $settings[$key] = is_numeric($settings[$key]) ? max(0, $settings[$key] + 0) : $defaults[$key];
        }

        $settings['enabled'] = (bool) $settings['enabled'];

        if (! in_array($settings['severity'], Alert::SEVERITIES, true)) {
            $settings['severity'] = $check->defaultSeverity();
        }

        return $settings;
    }

    /**
     * Run the checks if no process of the fleet ran them during the current interval.
     *
     * @return bool
     */
    public function runIfDue()
    {
        if (! static::enabled() || ! $this->lock->get('alerts:interval', $this->interval())) {
            return false;
        }

        return ! is_null($this->run());
    }

    /**
     * Run the checks and send what is due, unless another process is running them right now.
     *
     * Returns the outcome of each check that ran, keyed by slug, or null if the checks did not run.
     *
     * @param  bool  $outsideFleet
     * @return array<string, array{alerts: array<string, \Laravel\Horizon\Alerts\AlertState>, error: string|null, unavailable: string|null}>|null
     */
    public function run($outsideFleet = false)
    {
        if (! $this->lock->get('alerts:evaluating', 300)) {
            return null;
        }

        try {
            return $this->evaluate($outsideFleet);
        } finally {
            $this->lock->release('alerts:evaluating');
        }
    }

    /**
     * Run the checks and send what is due.
     *
     * Checks that only run from "horizon:check" are left alone in the fleet, alerts included.
     *
     * @param  bool  $outsideFleet
     * @return array<string, array{alerts: array<string, \Laravel\Horizon\Alerts\AlertState>, error: string|null, unavailable: string|null}>
     */
    protected function evaluate($outsideFleet)
    {
        $now = CarbonImmutable::now()->getTimestamp();

        $states = $this->alerts->states();
        $checks = $this->checks();

        // The alerts of a check that no longer exists are forgotten...
        foreach ($states as $key => $state) {
            if (! isset($checks[$state->alert->check])) {
                $this->stop($state, $now);
            }
        }

        $hold = [
            'quiet' => ! is_null($this->alerts->quietWindow($now)),
            'snoozes' => $this->alerts->snoozes($now),
        ];

        $results = [];

        foreach ($checks as $slug => $check) {
            if ($outsideFleet || $check->runsInFleet()) {
                $results[$slug] = $this->runCheck(
                    $check, array_filter($states, fn ($state) => $state->alert->check === $slug), $now, $hold
                );
            }
        }

        return $results;
    }

    /**
     * Run a check and move each of its alerts on to its next state.
     *
     * @param  \Laravel\Horizon\Alerts\Checks\Check  $check
     * @param  array<string, \Laravel\Horizon\Alerts\AlertState>  $previous
     * @param  int  $now
     * @param  array{quiet: bool, snoozes: array}  $hold
     * @return array{alerts: array<string, \Laravel\Horizon\Alerts\AlertState>, error: string|null, unavailable: string|null}
     */
    protected function runCheck(Check $check, array $previous, $now, array $hold)
    {
        $slug = $check->slug();

        $unavailable = $check->setting('enabled') ? $check->unavailable() : null;

        if (! $check->setting('enabled') || ! is_null($unavailable)) {
            foreach ($previous as $state) {
                $this->stop($state, $now);
            }

            $this->alerts->saveCheckStatus($slug, ['ran_at' => null, 'duration' => null, 'error' => null, 'unavailable' => $unavailable, 'alerts' => 0]);

            return ['alerts' => [], 'error' => null, 'unavailable' => $unavailable];
        }

        $started = microtime(true);

        try {
            $alerts = collect($check->run())
                ->filter(fn ($alert) => $alert instanceof Alert)
                ->each(fn ($alert) => $alert->check = $slug)
                ->keyBy(fn ($alert) => $alert->key)
                ->all();
        } catch (Throwable $e) {
            report($e);

            // A check that throws keeps its alerts as they were, so nothing recovers by mistake...
            $error = Str::limit(class_basename($e).': '.$e->getMessage(), 500);

            $this->alerts->saveCheckStatus($slug, [
                'ran_at' => $now, 'duration' => $this->millisecondsSince($started), 'error' => $error, 'unavailable' => null, 'alerts' => count($previous),
            ]);

            return ['alerts' => $previous, 'error' => $error, 'unavailable' => null];
        }

        $current = [];

        foreach (array_unique(array_merge(array_keys($previous), array_keys($alerts))) as $key) {
            [$state, $action] = AlertState::next(
                $previous[$key] ?? null, $alerts[$key] ?? null, $now,
                $check->setting('for', 0), $check->setting('cooldown', 900), $this->holdFor($key, $slug, $hold)
            );

            if ($state = $this->apply($previous[$key] ?? null, $state, $action, $now)) {
                $current[$key] = $state;
            }
        }

        $this->alerts->saveCheckStatus($slug, [
            'ran_at' => $now, 'duration' => $this->millisecondsSince($started), 'error' => null, 'unavailable' => null, 'alerts' => count($alerts),
        ]);

        return ['alerts' => $current, 'error' => null, 'unavailable' => null];
    }

    /**
     * Get the alerts that are pending, held, sent or resolving, keyed by alert key.
     *
     * @return array<string, \Laravel\Horizon\Alerts\AlertState>
     */
    public function firing()
    {
        return $this->alerts->states();
    }

    /**
     * Forget the given firing alert, or all of them, without sending recoveries.
     *
     * If the condition is still there, the alert starts over as a new firing on the next run.
     *
     * @param  string|null  $key
     * @param  string|null  $by
     * @return int
     */
    public function clear($key = null, $by = null)
    {
        return $this->whileChecksAreNotRunning(function () use ($key, $by) {
            $now = CarbonImmutable::now()->getTimestamp();

            $states = is_null($key) ? $this->alerts->states() : array_filter([$key => $this->alerts->find($key)]);

            foreach ($states as $state) {
                $this->alerts->forget($state->alert->key);

                if (! is_null($state->firingAt)) {
                    $this->alerts->recordHistory($state, 'cleared', $now, $by);
                }
            }

            return count($states);
        });
    }

    /**
     * Acknowledge a firing alert, which stops its notifications until it recovers.
     *
     * Its recovery is still sent, and if the condition comes back later, it pages again.
     *
     * @param  string  $key
     * @param  string  $by
     * @return bool
     */
    public function acknowledge($key, $by)
    {
        return $this->whileChecksAreNotRunning(function () use ($key, $by) {
            if (is_null($state = $this->alerts->find($key))) {
                return false;
            }

            $this->alerts->save($state->acknowledge($by, CarbonImmutable::now()->getTimestamp()));

            return true;
        });
    }

    /**
     * Snooze an alert, or every alert of a check ("check:{slug}"), for the given number of seconds.
     *
     * An alert that still fires when its snooze ends is sent then.
     *
     * @param  string  $target
     * @param  int  $seconds
     * @param  string|null  $by
     * @return int
     */
    public function snooze($target, $seconds, $by = null)
    {
        $this->alerts->snooze($target, $until = CarbonImmutable::now()->getTimestamp() + (int) $seconds, $by);

        return $until;
    }

    /**
     * Hold every notification but recoveries back for the given number of seconds.
     *
     * @param  int  $seconds
     * @param  string  $reason
     * @param  string|null  $by
     * @return void
     */
    public function suppress($seconds, $reason, $by = null)
    {
        $now = CarbonImmutable::now()->getTimestamp();

        $this->alerts->startQuietWindow($now, $now + (int) $seconds, $reason, $by);
    }

    /**
     * Get the snoozes that are active, keyed by alert key or "check:{slug}".
     *
     * @return array<string, array{until: int, by: string|null}>
     */
    public function snoozes()
    {
        return $this->alerts->snoozes(CarbonImmutable::now()->getTimestamp());
    }

    /**
     * Change the stored alerts while no process runs the checks, so a run does not overwrite the change.
     *
     * @param  callable  $callback
     * @return mixed
     *
     * @throws \RuntimeException
     */
    protected function whileChecksAreNotRunning(callable $callback)
    {
        for ($attempt = 1; $attempt <= 25; $attempt++) {
            if ($this->lock->get('alerts:evaluating', 300)) {
                try {
                    return $callback();
                } finally {
                    $this->lock->release('alerts:evaluating');
                }
            }

            usleep(200 * 1000);
        }

        throw new RuntimeException('The alert checks are running. Please try again in a moment.');
    }

    /**
     * Get the quiet window that holds notifications back, if one is active.
     *
     * @return array{until: int, reason: string|null, by: string|null, started_at: int}|null
     */
    public function quietWindow()
    {
        return $this->alerts->quietWindow(CarbonImmutable::now()->getTimestamp());
    }

    /**
     * End the quiet window now, so what still fires is sent on the next run.
     *
     * @return void
     */
    public function endQuietWindow()
    {
        $this->alerts->endQuietWindow();
    }

    /**
     * Send a test alert of the given severity down its route, whatever the alerts settings.
     *
     * @param  string  $severity
     * @return array{channels: array<int, string>, sent: array<int, string>, failed: array<string, string>}
     */
    public function sendTest($severity = 'critical')
    {
        $alert = new Alert(
            'test:'.$severity, 'test', $severity, 'Test alert',
            "This is a test alert from Horizon. If you can read it, [{$severity}] alerts reach you here.",
            ['severity' => $severity], url(trim((string) config('horizon.path'), '/').'/alerts')
        );

        return ['channels' => array_keys($this->notifier->channelsFor($severity))]
            + $this->notifier->send($alert, 'firing', false, 0, true);
    }

    /**
     * Carry out the action decided for an alert and store its new state.
     *
     * @param  \Laravel\Horizon\Alerts\AlertState|null  $previous
     * @param  \Laravel\Horizon\Alerts\AlertState|null  $state
     * @param  string  $action
     * @param  int  $now
     * @return \Laravel\Horizon\Alerts\AlertState|null
     */
    protected function apply($previous, $state, $action, $now)
    {
        switch ($action) {
            case AlertState::SEND:
            case AlertState::REPEAT:
                $result = $this->notifier->send($state->alert, 'firing', $action === AlertState::REPEAT, $state->duration($now));

                $this->delivered($result)
                    ? $state->notified($now, $result['sent'], $result['failed'])
                    : $state->undelivered($result['failed']);

                break;

            case AlertState::RESOLVE:
                if ($now - $state->resolvedAt >= static::RECOVERY_RETRIES_FOR) {
                    $this->alerts->forget($state->alert->key);
                    $this->alerts->recordHistory($state, 'recovery_undelivered', $now);

                    return null;
                }

                $result = $this->notifier->send($state->alert, 'resolved', false, $state->duration());

                if (! $this->delivered($result)) {
                    $state->failedChannels = $result['failed'];

                    break;
                }

                $this->alerts->forget($state->alert->key);
                $this->alerts->recordHistory($state, 'resolved', $now);

                return null;

            case AlertState::FORGET:
                $this->alerts->forget($previous->alert->key);

                if (! is_null($previous->firingAt)) {
                    $this->alerts->recordHistory($previous, 'resolved', $now);
                }

                return null;
        }

        if ($state) {
            $this->alerts->save($state);
        }

        return $state;
    }

    /**
     * Forget an alert whose check stopped running, without a recovery.
     *
     * @param  \Laravel\Horizon\Alerts\AlertState  $state
     * @param  int  $now
     * @return void
     */
    protected function stop(AlertState $state, $now)
    {
        $this->alerts->forget($state->alert->key);

        if (! is_null($state->firingAt)) {
            $this->alerts->recordHistory($state, 'check_stopped', $now);
        }
    }

    /**
     * Determine why the notifications of the given alert are held back right now, if they are.
     *
     * @param  string  $key
     * @param  string  $slug
     * @param  array{quiet: bool, snoozes: array}  $hold
     * @return string|null
     */
    protected function holdFor($key, $slug, array $hold)
    {
        return match (true) {
            $hold['quiet'] => AlertState::QUIET,
            isset($hold['snoozes'][$key]), isset($hold['snoozes']['check:'.$slug]) => AlertState::SNOOZED,
            default => null,
        };
    }

    /**
     * Determine if a notification reached a channel, or had no channel to go to.
     *
     * @param  array{sent: array, failed: array}  $result
     * @return bool
     */
    protected function delivered(array $result)
    {
        return ! empty($result['sent']) || empty($result['failed']);
    }

    /**
     * Get the milliseconds since the given time.
     *
     * @param  float  $started
     * @return int
     */
    protected function millisecondsSince($started)
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
