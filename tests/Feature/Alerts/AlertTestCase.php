<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Laravel\Horizon\Alerts\AlertManager;
use Laravel\Horizon\Alerts\AlertNotifier;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeCheck;
use Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeNotifier;
use Laravel\Horizon\Tests\IntegrationTest;

abstract class AlertTestCase extends IntegrationTest
{
    /**
     * The fake notifier.
     *
     * @var \Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeNotifier
     */
    protected $notifier;

    protected function setUp(): void
    {
        parent::setUp();

        FakeCheck::reset();
        $this->resetNotificationRoutes();

        config(['horizon.alerts.enabled' => true]);

        $this->freezeSecond();
    }

    protected function tearDown(): void
    {
        Horizon::$alertChecks = [];

        FakeCheck::reset();
        $this->resetNotificationRoutes();

        parent::tearDown();
    }

    /**
     * Forget the notification routes given to Horizon.
     *
     * @return void
     */
    protected function resetNotificationRoutes()
    {
        Horizon::$email = Horizon::$slackWebhookUrl = Horizon::$slackChannel = Horizon::$smsNumber = null;
    }

    /**
     * Run only the fake check, recording notifications instead of sending them.
     *
     * @param  array  $settings
     * @return void
     */
    protected function onlyFakeCheck(array $settings = [])
    {
        Horizon::alertCheck(FakeCheck::class);

        foreach (AlertManager::$checks as $check) {
            config(['horizon.alerts.checks.'.app($check)->slug().'.enabled' => false]);
        }

        config(['horizon.alerts.checks.fake' => $settings]);

        $this->fakeNotifier();
    }

    /**
     * Record notifications instead of sending them.
     *
     * @return \Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeNotifier
     */
    protected function fakeNotifier()
    {
        $this->app->instance(AlertNotifier::class, $this->notifier = new FakeNotifier);

        $this->app->forgetInstance(AlertManager::class);

        return $this->notifier;
    }

    /**
     * Run the alert checks.
     *
     * @param  bool  $outsideFleet
     * @return array|null
     */
    protected function runChecks($outsideFleet = false)
    {
        return app(AlertManager::class)->run($outsideFleet);
    }

    /**
     * Get the stored states of the alerts, keyed by alert key.
     *
     * @return array<string, \Laravel\Horizon\Alerts\AlertState>
     */
    protected function states()
    {
        return app(AlertRepository::class)->states();
    }

    /**
     * Get the alerts of the given check that are pending, held or sent, keyed by alert key.
     *
     * @param  string  $check
     * @return array<string, \Laravel\Horizon\Alerts\Alert>
     */
    protected function alertsOf($check)
    {
        return collect($this->states())
            ->filter(fn ($state) => $state->alert->check === $check)
            ->map(fn ($state) => $state->alert)
            ->all();
    }
}
