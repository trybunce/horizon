<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Events\MasterSupervisorDeployed;
use Laravel\Horizon\Notifications\AlertNotification;
use Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeCheck;
use RuntimeException;

class AlertCommandsTest extends AlertTestCase
{
    public function test_check_exits_successfully_when_every_check_is_happy()
    {
        $this->onlyCheck('horizon_down');
        $this->runningMasters(['master-1' => 'running']);

        $this->artisan('horizon:check')
            ->expectsOutputToContain('All checks are happy.')
            ->assertExitCode(0);
    }

    public function test_check_runs_horizon_down_and_fails_while_an_alert_is_still_inside_its_for_window()
    {
        $this->onlyCheck('horizon_down');
        $this->runningMasters([]);

        $this->artisan('horizon:check')
            ->expectsOutputToContain('Horizon is not running')
            ->assertExitCode(1);

        $this->assertSame('pending', $this->states()['horizon_down:fleet']->status());
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_check_fails_when_a_check_throws()
    {
        $this->onlyFakeCheck();
        FakeCheck::$exception = new RuntimeException('Redis went away');

        $this->artisan('horizon:check')
            ->expectsOutputToContain('RuntimeException: Redis went away')
            ->assertExitCode(1);
    }

    public function test_check_does_nothing_while_alerts_are_disabled()
    {
        $this->onlyFakeCheck();
        FakeCheck::$subjects = ['a'];
        config(['horizon.alerts.enabled' => false]);

        $this->artisan('horizon:check')
            ->expectsOutputToContain('Horizon alerts are disabled.')
            ->assertExitCode(0);

        $this->assertSame(0, FakeCheck::$runs);
    }

    public function test_alerts_lists_what_is_firing_and_the_quiet_window()
    {
        $this->onlyFakeCheck(['for' => 300]);
        FakeCheck::$subjects = ['a'];
        $this->runChecks();

        event(new MasterSupervisorDeployed('master-1'));

        $this->assertSame(0, Artisan::call('horizon:alerts'));

        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/Fake a\s+\|\s+pending/', $output);
        $this->assertStringContainsString('Notifications are held back until', $output);
    }

    public function test_alerts_shows_the_history()
    {
        $this->onlyFakeCheck();
        FakeCheck::$subjects = ['a'];
        $this->runChecks();
        FakeCheck::$subjects = [];
        $this->travel(90)->seconds();
        $this->runChecks();

        $this->assertSame(0, Artisan::call('horizon:alerts', ['--history' => true]));

        $this->assertMatchesRegularExpression('/1m 30s\s+\|\s+warning\s+\|\s+Fake a\s+\|\s+resolved/', Artisan::output());
    }

    public function test_alerts_can_clear_the_firing_alerts_without_a_recovery()
    {
        $this->onlyFakeCheck();
        FakeCheck::$subjects = ['a', 'b'];
        $this->runChecks();

        $this->artisan('horizon:alerts', ['--clear' => true])
            ->expectsOutputToContain('Cleared 2 alerts.')
            ->assertExitCode(0);

        $this->assertSame([], $this->states());
        $this->assertSame(['firing'], $this->notifier->sentFor('fake:a'));
        $this->assertSame('cleared', app(AlertRepository::class)->history()[0]['ended']);
    }

    public function test_alerts_can_end_the_quiet_window()
    {
        $this->onlyFakeCheck();

        event(new MasterSupervisorDeployed('master-1'));

        $this->artisan('horizon:alerts', ['--end-quiet-window' => true])
            ->expectsOutputToContain('The quiet window ended.')
            ->assertExitCode(0);

        $this->assertNull(app(AlertRepository::class)->quietWindow(Carbon::now()->getTimestamp()));
    }

    public function test_alerts_warns_about_settings_that_do_nothing()
    {
        $this->onlyCheck('queue_wait', ['queues' => ['redis:missing' => 30, 'default' => 'soon']]);
        $this->workPools(['redis:high,default' => 1]);

        config([
            'horizon.alerts.channels' => ['mail' => 'ops@example.com'],
            'horizon.alerts.routes' => ['critical' => ['sms']],
            'horizon.waits' => ['redis:default' => 30],
        ]);

        $this->artisan('horizon:alerts')
            ->expectsOutputToContain('The [critical] route names [sms], which has no destination.')
            ->expectsOutputToContain('[queue_wait.queues.redis:missing] names no running queue or pool.')
            ->expectsOutputToContain('[queue_wait.queues.default] is not a number.')
            ->expectsOutputToContain('[waits.redis:default] names a queue that runs in the pool [redis:high,default]')
            ->assertExitCode(0);
    }

    public function test_alert_test_sends_down_every_channel_ignoring_every_setting()
    {
        Notification::fake();

        config([
            'horizon.alerts.enabled' => false,
            'horizon.alerts.channels' => ['mail' => 'ops@example.com', 'slack' => 'https://hooks.slack.com/services/x'],
        ]);

        $this->artisan('horizon:alert:test')
            ->expectsOutputToContain('Sent a test alert to: mail, slack')
            ->assertExitCode(0);

        Notification::assertSentOnDemandTimes(AlertNotification::class, 2);
        Notification::assertSentOnDemand(AlertNotification::class, fn ($notification) => $notification->test && $notification->alert->severity === 'critical');
    }

    public function test_alert_test_follows_the_route_of_the_given_severity()
    {
        Notification::fake();

        config([
            'horizon.alerts.channels' => ['mail' => 'ops@example.com', 'slack' => 'https://hooks.slack.com/services/x'],
            'horizon.alerts.routes' => ['warning' => ['slack']],
        ]);

        $this->artisan('horizon:alert:test', ['--severity' => 'warning'])
            ->expectsOutputToContain('Sent a test alert to: slack')
            ->assertExitCode(0);
    }

    public function test_alert_test_reports_failed_channels()
    {
        Http::fake(['*' => Http::response('', 500)]);

        config([
            'mail.default' => 'array',
            'horizon.alerts.channels' => ['mail' => 'ops@example.com', 'webhook' => 'https://example.com/hooks/secret'],
        ]);

        $this->artisan('horizon:alert:test')
            ->expectsOutputToContain('Sent a test alert to: mail')
            ->expectsOutputToContain('Could not send to webhook (RequestException)')
            ->doesntExpectOutputToContain('secret')
            ->assertExitCode(1);
    }

    public function test_alert_test_fails_without_a_channel_or_with_an_unknown_severity()
    {
        $this->artisan('horizon:alert:test')
            ->expectsOutputToContain('No channel has a destination for [critical] alerts.')
            ->assertExitCode(1);

        $this->artisan('horizon:alert:test', ['--severity' => 'urgent'])
            ->expectsOutputToContain('The severity must be one of: critical, warning, info.')
            ->assertExitCode(1);
    }
}
