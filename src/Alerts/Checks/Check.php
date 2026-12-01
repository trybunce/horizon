<?php

namespace Laravel\Horizon\Alerts\Checks;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Alerts\Alert;
use Laravel\Horizon\Alerts\AlertEvents;
use Laravel\Horizon\Alerts\CounterHistory;
use Laravel\Horizon\Alerts\Fleet;

abstract class Check
{
    /**
     * The effective settings of the check.
     *
     * @var array
     */
    public $settings = [];

    /**
     * Get the slug of the check, which names it in the configuration and in alert keys.
     *
     * @return string
     */
    abstract public function slug();

    /**
     * Run the check and get the alerts that fire right now.
     *
     * An alert the check no longer returns has recovered. A check that throws keeps its alerts.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    abstract public function run();

    /**
     * Get the severity of the check's alerts when the configuration does not set one.
     *
     * @return string
     */
    public function defaultSeverity()
    {
        return 'warning';
    }

    /**
     * Get the default settings of the check, such as "for", "threshold" and "window".
     *
     * @return array
     */
    public function defaults()
    {
        return [];
    }

    /**
     * Get why the check can not run, such as a feature it needs being off, or null when it can.
     *
     * @return string|null
     */
    public function unavailable()
    {
        return null;
    }

    /**
     * Determine if the check runs in the fleet, or only from the "horizon:check" command.
     *
     * @return bool
     */
    public function runsInFleet()
    {
        return true;
    }

    /**
     * Use the given effective settings.
     *
     * @param  array  $settings
     * @return $this
     */
    public function configure(array $settings)
    {
        $this->settings = $settings;

        return $this;
    }

    /**
     * Get a setting of the check.
     *
     * @param  string  $key
     * @param  mixed  $default
     * @return mixed
     */
    public function setting($key, $default = null)
    {
        return array_key_exists($key, $this->settings) ? $this->settings[$key] : $default;
    }

    /**
     * Make an alert of this check about the given subject.
     *
     * @param  string  $subject
     * @param  string  $title
     * @param  string  $summary
     * @param  array  $context
     * @param  string|null  $url
     * @return \Laravel\Horizon\Alerts\Alert
     */
    protected function alert($subject, $title, $summary, array $context = [], $url = null)
    {
        return new Alert(
            $this->slug().':'.$subject, $this->slug(), $this->setting('severity', $this->defaultSeverity()),
            $title, $summary, $context, $url
        );
    }

    /**
     * Get the fleet inspector.
     *
     * @return \Laravel\Horizon\Alerts\Fleet
     */
    protected function fleet()
    {
        return app(Fleet::class);
    }

    /**
     * Get the counter history.
     *
     * @return \Laravel\Horizon\Alerts\CounterHistory
     */
    protected function counters()
    {
        return app(CounterHistory::class);
    }

    /**
     * Get the events recorded for the checks.
     *
     * @return \Laravel\Horizon\Alerts\AlertEvents
     */
    protected function events()
    {
        return app(AlertEvents::class);
    }

    /**
     * Get the current time as a UNIX timestamp.
     *
     * @return int
     */
    protected function now()
    {
        return CarbonImmutable::now()->getTimestamp();
    }

    /**
     * Get the number of seconds as text, such as "90s".
     *
     * @param  int|float  $seconds
     * @return string
     */
    protected function seconds($seconds)
    {
        return (is_float($seconds) && floor($seconds) != $seconds ? round($seconds, 2) : (int) $seconds).'s';
    }

    /**
     * Get the URL of the given page of the dashboard.
     *
     * @param  string  $page
     * @return string
     */
    protected function dashboardUrl($page = '')
    {
        return url(trim((string) config('horizon.path'), '/').'/'.ltrim($page, '/'));
    }
}
