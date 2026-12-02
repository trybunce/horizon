<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Horizon\Alerts\AlertManager;
use Laravel\Horizon\Alerts\AlertNotifier;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Notifications\AlertNotification;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeCheck;
use Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeNotifier;

class AlertsControllerTest extends ControllerTest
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

        $this->freezeSecond();

        FakeCheck::reset();
        Horizon::alertCheck(FakeCheck::class);

        config(['horizon.alerts.enabled' => true]);

        foreach (AlertManager::$checks as $check) {
            config(['horizon.alerts.checks.'.app($check)->slug() => ['enabled' => false]]);
        }

        $this->app->instance(AlertNotifier::class, $this->notifier = new FakeNotifier);
    }

    protected function tearDown(): void
    {
        Horizon::$alertChecks = [];
        FakeCheck::reset();

        parent::tearDown();
    }

    public function test_the_api_is_not_found_while_alerts_are_disabled()
    {
        config(['horizon.alerts.enabled' => false]);

        $this->actingAs($this->user())->getJson('/horizon/api/alerts')->assertNotFound();
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/test')->assertNotFound();
    }

    public function test_the_firing_alerts_are_listed_with_their_status_and_the_quiet_window()
    {
        config(['horizon.alerts.checks.fake' => ['for' => 300]]);
        FakeCheck::$subjects = ['a'];
        $this->runChecks();

        $this->actingAs($this->user())->postJson('/horizon/api/alerts/quiet', ['minutes' => 30, 'reason' => 'Migrating the database'])->assertOk();

        $response = $this->actingAs($this->user())->getJson('/horizon/api/alerts')->assertOk();

        $this->assertSame('fake:a', $response->json('alerts.0.alert.key'));
        $this->assertSame('pending', $response->json('alerts.0.status'));
        $this->assertSame('Migrating the database', $response->json('quiet_window.reason'));
        $this->assertSame('taylor@laravel.com', $response->json('quiet_window.by'));
        $this->assertSame(Carbon::now()->getTimestamp() + 1800, $response->json('quiet_window.until'));
    }

    public function test_the_quiet_window_can_be_ended_now()
    {
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/quiet', ['minutes' => 30, 'reason' => 'Deploy'])->assertOk();
        $this->actingAs($this->user())->deleteJson('/horizon/api/alerts/quiet')->assertOk();

        $this->assertNull($this->actingAs($this->user())->getJson('/horizon/api/alerts')->json('quiet_window'));
    }

    public function test_a_quiet_window_needs_a_reason_and_a_sensible_length()
    {
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/quiet', ['minutes' => 30])->assertJsonValidationErrors('reason');
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/quiet', ['minutes' => 0, 'reason' => 'x'])->assertJsonValidationErrors('minutes');
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/quiet', ['minutes' => 1441, 'reason' => 'x'])->assertJsonValidationErrors('minutes');
    }

    public function test_an_acknowledged_alert_stops_reminding_records_who_and_pages_again_when_it_returns()
    {
        FakeCheck::$subjects = ['a'];
        $this->runChecks();

        $this->actingAs($this->user())->postJson('/horizon/api/alerts/acknowledge', ['key' => 'fake:a'])->assertOk();

        $this->assertSame('taylor@laravel.com', app(AlertRepository::class)->find('fake:a')->acknowledgedBy);

        $this->travel(2000)->seconds();
        $this->runChecks();
        $this->assertSame(['firing'], $this->notifier->sentFor('fake:a'));

        FakeCheck::$subjects = [];
        $this->travel(60)->seconds();
        $this->runChecks();
        $this->assertSame(['firing', 'resolved'], $this->notifier->sentFor('fake:a'));

        FakeCheck::$subjects = ['a'];
        $this->travel(60)->seconds();
        $this->runChecks();
        $this->assertSame(['firing', 'resolved', 'firing'], $this->notifier->sentFor('fake:a'));
    }

    public function test_acknowledging_an_alert_that_is_not_firing_is_not_found()
    {
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/acknowledge', ['key' => 'fake:a'])->assertNotFound();
    }

    public function test_a_snoozed_alert_is_held_and_sent_when_its_snooze_ends_if_still_firing()
    {
        config(['horizon.alerts.checks.fake' => ['for' => 120]]);
        FakeCheck::$subjects = ['a'];
        $this->runChecks();

        $this->actingAs($this->user())->postJson('/horizon/api/alerts/snooze', ['key' => 'fake:a', 'minutes' => 15])->assertOk();

        $this->travel(120)->seconds();
        $this->runChecks();
        $this->assertSame('held', app(AlertRepository::class)->find('fake:a')->status());
        $this->assertSame([], $this->notifier->sent);

        $this->travel(781)->seconds();
        $this->runChecks();
        $this->assertSame(['firing'], $this->notifier->sentFor('fake:a'));
    }

    public function test_a_whole_check_can_be_snoozed()
    {
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/snooze', ['check' => 'fake', 'minutes' => 60])->assertOk();

        FakeCheck::$subjects = ['a', 'b'];
        $this->runChecks();

        $this->assertSame([], $this->notifier->sent);
        $this->assertSame(Carbon::now()->getTimestamp() + 3600, $this->actingAs($this->user())->getJson('/horizon/api/alerts')->json('alerts.1.snoozed_until'));
    }

    public function test_a_snooze_lasts_between_15_minutes_and_a_day_and_needs_a_known_target()
    {
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/snooze', ['check' => 'fake', 'minutes' => 14])->assertJsonValidationErrors('minutes');
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/snooze', ['check' => 'fake', 'minutes' => 1441])->assertJsonValidationErrors('minutes');
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/snooze', ['check' => 'unknown', 'minutes' => 15])->assertNotFound();
        $this->actingAs($this->user())->postJson('/horizon/api/alerts/snooze', ['key' => 'fake:a', 'minutes' => 15])->assertNotFound();
    }

    public function test_a_cleared_alert_is_forgotten_without_a_recovery_and_records_who()
    {
        FakeCheck::$subjects = ['a'];
        $this->runChecks();

        $this->actingAs($this->user())->postJson('/horizon/api/alerts/clear', ['key' => 'fake:a'])->assertOk();

        $this->assertSame([], app(AlertRepository::class)->states());
        $this->assertSame(['firing'], $this->notifier->sentFor('fake:a'));

        $history = $this->actingAs($this->user())->getJson('/horizon/api/alerts/history')->json('history');
        $this->assertSame('cleared', $history[0]['ended']);
        $this->assertSame('taylor@laravel.com', $history[0]['by']);
    }

    public function test_the_history_can_be_filtered_by_check_and_severity()
    {
        config(['horizon.alerts.checks.fake' => ['severity' => 'info']]);
        FakeCheck::$subjects = ['a'];
        $this->runChecks();
        FakeCheck::$subjects = [];
        $this->runChecks();

        $this->assertCount(1, $this->actingAs($this->user())->getJson('/horizon/api/alerts/history?check=fake&severity=info')->json('history'));
        $this->assertCount(0, $this->actingAs($this->user())->getJson('/horizon/api/alerts/history?severity=critical')->json('history'));
        $this->assertCount(0, $this->actingAs($this->user())->getJson('/horizon/api/alerts/history?check=queue_wait')->json('history'));
    }

    public function test_the_checks_show_their_effective_settings_why_they_do_not_run_and_their_last_run()
    {
        config([
            'horizon.lock_insights' => false,
            'horizon.alerts.checks.fake' => ['for' => 45],
            'horizon.alerts.checks.stranded_lock' => ['enabled' => true],
            'horizon.alerts.channels' => ['webhook' => 'https://example.com/hooks/secret-token', 'webhook_headers' => ['Authorization' => 'Bearer hidden']],
        ]);

        $this->runChecks();

        $response = $this->actingAs($this->user())->getJson('/horizon/api/alerts/checks')->assertOk();
        $checks = collect($response->json('checks'))->keyBy('slug');

        $this->assertSame(45, $checks['fake']['settings']['for']);
        $this->assertSame(Carbon::now()->getTimestamp(), $checks['fake']['last_run']['ran_at']);
        $this->assertSame('fleet', $checks['fake']['runs_in']);
        $this->assertSame('horizon:check', $checks['horizon_down']['runs_in']);
        $this->assertSame('Turned off in the configuration.', $checks['queue_wait']['not_running']);
        $this->assertStringContainsString('horizon.lock_insights', $checks['stranded_lock']['not_running']);
        $this->assertSame(['webhook'], $response->json('routes.critical'));

        $this->assertStringNotContainsString('secret-token', $response->getContent());
        $this->assertStringNotContainsString('hidden', $response->getContent());
    }

    public function test_a_test_alert_can_be_sent_and_reports_failed_channels()
    {
        Notification::fake();

        $this->app->forgetInstance(AlertNotifier::class);
        $this->app->forgetInstance(AlertManager::class);

        config(['horizon.alerts.channels' => ['mail' => 'ops@example.com']]);

        $response = $this->actingAs($this->user())->postJson('/horizon/api/alerts/test', ['severity' => 'warning'])->assertOk();

        $this->assertSame(['mail'], $response->json('sent'));
        $this->assertSame([], $response->json('failed'));
        Notification::assertSentOnDemand(AlertNotification::class, fn ($notification) => $notification->test && $notification->alert->severity === 'warning');

        $this->actingAs($this->user())->postJson('/horizon/api/alerts/test', ['severity' => 'urgent'])->assertJsonValidationErrors('severity');
    }

    /**
     * Run the alert checks.
     *
     * @return void
     */
    protected function runChecks()
    {
        $this->app->forgetInstance(AlertManager::class);

        app(AlertManager::class)->run();
    }

    /**
     * Get a dashboard user.
     *
     * @return \Laravel\Horizon\Tests\Controller\Fakes\User
     */
    protected function user()
    {
        return (new Fakes\User)->forceFill(['email' => 'taylor@laravel.com']);
    }
}
