<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Laravel\Horizon\Alerts\Alert;
use Laravel\Horizon\Alerts\AlertManager;
use Laravel\Horizon\Alerts\AlertNotifier;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Alerts\ConfigurationWarnings;

class AlertsController extends Controller
{
    /**
     * The alert manager instance.
     *
     * @var \Laravel\Horizon\Alerts\AlertManager
     */
    public $manager;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Alerts\AlertManager  $manager
     * @return void
     */
    public function __construct(AlertManager $manager)
    {
        parent::__construct();

        $this->manager = $manager;

        $this->middleware(function ($request, $next) {
            abort_unless(AlertManager::enabled(), 404);

            return $next($request);
        });
    }

    /**
     * Get the alerts that are pending, held, sent or resolving, and the quiet window.
     *
     * @return array
     */
    public function index()
    {
        $now = Carbon::now()->getTimestamp();
        $snoozes = $this->manager->snoozes();

        return [
            'now' => $now,
            'quiet_window' => $this->manager->quietWindow(),
            'alerts' => collect($this->manager->firing())->map(fn ($state) => $state->toArray() + [
                'duration' => $state->duration($now),
                'snoozed_until' => $snoozes[$state->alert->key]['until'] ?? $snoozes['check:'.$state->alert->check]['until'] ?? null,
            ])->values()->all(),
        ];
    }

    /**
     * Get one row per past firing, newest first, optionally of a check or severity only.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function history(Request $request)
    {
        $filters = $request->validate([
            'check' => ['nullable', 'string', 'max:255'],
            'severity' => ['nullable', Rule::in(Alert::SEVERITIES)],
        ]);

        return [
            'history' => collect(app(AlertRepository::class)->history())
                ->when($filters['check'] ?? null, fn ($history, $check) => $history->where('check', $check))
                ->when($filters['severity'] ?? null, fn ($history, $severity) => $history->where('severity', $severity))
                ->values()
                ->all(),
        ];
    }

    /**
     * Get every check with its effective settings, why it does not run and how its last run went.
     *
     * Channel destinations and webhook headers are secrets, so only the names of the channels are shown.
     *
     * @return array
     */
    public function checks()
    {
        $statuses = app(AlertRepository::class)->checkStatuses();
        $snoozes = $this->manager->snoozes();

        return [
            'interval' => $this->manager->interval(),
            'checks' => collect($this->manager->checks())->map(fn ($check, $slug) => [
                'slug' => $slug,
                'enabled' => (bool) $check->setting('enabled'),
                'severity' => $check->setting('severity'),
                'settings' => Arr::except($check->settings, ['enabled', 'severity']),
                'runs_in' => $check->runsInFleet() ? 'fleet' : 'horizon:check',
                'not_running' => $check->setting('enabled') ? $check->unavailable() : 'Turned off in the configuration.',
                'last_run' => $statuses[$slug] ?? null,
                'snoozed_until' => $snoozes['check:'.$slug]['until'] ?? null,
            ])->values()->all(),
            'routes' => collect(Alert::SEVERITIES)->mapWithKeys(fn ($severity) => [
                $severity => array_keys(app(AlertNotifier::class)->channelsFor($severity)),
            ])->all(),
            'warnings' => app(ConfigurationWarnings::class)->all(),
        ];
    }

    /**
     * Acknowledge a firing alert, which stops its reminders until it recovers.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function acknowledge(Request $request)
    {
        $request->validate(['key' => ['required', 'string', 'max:1000']]);

        abort_unless($this->manager->acknowledge($request->input('key'), $this->actor($request)), 404);

        return ['acknowledged' => true];
    }

    /**
     * Snooze one alert or every alert of a check for 15 minutes to a day.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function snooze(Request $request)
    {
        $request->validate([
            'key' => ['required_without:check', 'nullable', 'string', 'max:1000'],
            'check' => ['required_without:key', 'nullable', 'string', 'max:255'],
            'minutes' => ['required', 'integer', 'min:15', 'max:1440'],
        ]);

        if ($request->filled('key')) {
            abort_unless(array_key_exists($target = $request->input('key'), $this->manager->firing()), 404);
        } else {
            abort_unless(array_key_exists($check = $request->input('check'), $this->manager->checks()), 404);

            $target = 'check:'.$check;
        }

        return ['snoozed_until' => $this->manager->snooze($target, $request->integer('minutes') * 60, $this->actor($request))];
    }

    /**
     * Forget a firing alert without sending its recovery.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function clear(Request $request)
    {
        $request->validate(['key' => ['required', 'string', 'max:1000']]);

        abort_unless($this->manager->clear($request->input('key'), $this->actor($request)) > 0, 404);

        return ['cleared' => true];
    }

    /**
     * Send a test alert down the route of the given severity, whatever the alerts settings.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function test(Request $request)
    {
        $request->validate(['severity' => ['nullable', Rule::in(Alert::SEVERITIES)]]);

        return $this->manager->sendTest($request->input('severity', 'critical'));
    }

    /**
     * Hold notifications back for a while, with a reason.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function suppress(Request $request)
    {
        $request->validate([
            'minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $this->manager->suppress($request->integer('minutes') * 60, $request->input('reason'), $this->actor($request));

        return ['quiet_window' => $this->manager->quietWindow()];
    }

    /**
     * End the quiet window now.
     *
     * @return array
     */
    public function endQuietWindow()
    {
        $this->manager->endQuietWindow();

        return ['quiet_window' => null];
    }

    /**
     * Get the name of the user acting on the alerts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string
     */
    protected function actor(Request $request)
    {
        $user = $request->user();

        return (string) ($user?->email ?? $user?->name ?? $user?->getAuthIdentifier() ?? 'dashboard');
    }
}
