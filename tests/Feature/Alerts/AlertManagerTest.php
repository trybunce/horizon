<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Laravel\Horizon\Alerts\AlertManager;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Events\MasterSupervisorDeployed;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Listeners\RunAlertChecks;
use Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeCheck;
use RuntimeException;

class AlertManagerTest extends AlertTestCase
{
    public function test_alerts_are_off_without_an_alerts_block_or_its_enabled_flag()
    {
        $this->onlyFakeCheck();
        FakeCheck::$subjects = ['a'];

        config(['horizon.alerts' => null]);
        $this->assertFalse(AlertManager::enabled());

        config(['horizon.alerts' => ['interval' => 60]]);
        $this->assertFalse(AlertManager::enabled());
        $this->assertFalse(app(AlertManager::class)->runIfDue());

        $this->assertSame(0, FakeCheck::$runs);
    }

    public function test_an_alert_goes_from_pending_to_sent_to_still_firing_to_resolved()
    {
        $this->onlyFakeCheck(['for' => 120]);
        FakeCheck::$subjects = ['a'];

        $this->runChecks();
        $this->assertSame('pending', $this->states()['fake:a']->status());

        $this->travel(119)->seconds();
        $this->runChecks();
        $this->assertSame([], $this->notifier->sent);

        $this->travel(1)->seconds();
        $this->runChecks();
        $this->assertSame([['fake:a', 'firing', false, 120]], $this->notifier->sent);
        $this->assertSame('sent', $this->states()['fake:a']->status());

        $this->travel(899)->seconds();
        $this->runChecks();
        $this->assertSame(['firing'], $this->notifier->sentFor('fake:a'));

        $this->travel(1)->seconds();
        $this->runChecks();
        $this->assertSame(['firing', 'repeat'], $this->notifier->sentFor('fake:a'));

        FakeCheck::$subjects = [];
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['fake:a', 'resolved', false, 1080], end($this->notifier->sent));
        $this->assertSame([], $this->states());

        $history = app(AlertRepository::class)->history();
        $this->assertCount(1, $history);
        $this->assertSame('fake:a', $history[0]['key']);
        $this->assertSame('resolved', $history[0]['ended']);
        $this->assertSame(1080, $history[0]['duration']);
        $this->assertSame(2, $history[0]['notifications']);
    }

    public function test_a_condition_that_clears_inside_its_for_window_is_never_sent_or_kept()
    {
        $this->onlyFakeCheck(['for' => 300]);
        FakeCheck::$subjects = ['a'];

        $this->runChecks();

        FakeCheck::$subjects = [];
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame([], $this->notifier->sent);
        $this->assertSame([], $this->states());
        $this->assertSame([], app(AlertRepository::class)->history());
    }

    public function test_a_cooldown_of_zero_sends_once()
    {
        config(['horizon.alerts.cooldown' => 0]);
        $this->onlyFakeCheck();
        FakeCheck::$subjects = ['a'];

        foreach (range(1, 5) as $run) {
            $this->runChecks();
            $this->travel(1000)->seconds();
        }

        $this->assertSame(['firing'], $this->notifier->sentFor('fake:a'));
    }

    public function test_the_check_settings_override_the_global_cooldown_and_the_default_severity()
    {
        config(['horizon.alerts.cooldown' => 900]);
        $this->onlyFakeCheck(['cooldown' => 60, 'severity' => 'critical']);
        FakeCheck::$subjects = ['a'];

        $this->runChecks();
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['firing', 'repeat'], $this->notifier->sentFor('fake:a'));
        $this->assertSame('critical', $this->states()['fake:a']->alert->severity);
    }

    public function test_an_alert_the_check_no_longer_returns_has_recovered()
    {
        $this->onlyFakeCheck();
        FakeCheck::$subjects = ['a', 'b'];
        $this->runChecks();

        FakeCheck::$subjects = ['a'];
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['firing', 'resolved'], $this->notifier->sentFor('fake:b'));
        $this->assertSame(['fake:a'], array_keys($this->states()));
    }

    public function test_a_check_that_throws_keeps_its_alerts()
    {
        $this->onlyFakeCheck();
        FakeCheck::$subjects = ['a'];
        $this->runChecks();

        FakeCheck::$exception = new RuntimeException('Redis went away');
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['firing'], $this->notifier->sentFor('fake:a'));
        $this->assertArrayHasKey('fake:a', $this->states());
        $this->assertSame('RuntimeException: Redis went away', app(AlertRepository::class)->checkStatuses()['fake']['error']);

        FakeCheck::$exception = null;
        FakeCheck::$subjects = [];
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['firing', 'resolved'], $this->notifier->sentFor('fake:a'));
        $this->assertNull(app(AlertRepository::class)->checkStatuses()['fake']['error']);
    }

    public function test_a_deploy_starts_a_quiet_window_and_alerts_still_firing_are_sent_when_it_ends()
    {
        config(['horizon.alerts.suppress_after_deploy' => 300]);
        $this->onlyFakeCheck(['for' => 120]);

        event(new MasterSupervisorDeployed('master-1'));

        FakeCheck::$subjects = ['a'];
        $this->runChecks();
        $this->travel(120)->seconds();
        $this->runChecks();

        $this->assertSame([], $this->notifier->sent);
        $this->assertSame('held', $this->states()['fake:a']->status());

        $this->travel(181)->seconds();
        $this->runChecks();

        $this->assertSame([['fake:a', 'firing', false, 301]], $this->notifier->sent);
    }

    public function test_a_recovery_is_sent_during_a_quiet_window()
    {
        config(['horizon.alerts.suppress_after_deploy' => 300]);
        $this->onlyFakeCheck();
        FakeCheck::$subjects = ['a'];
        $this->runChecks();

        event(new MasterSupervisorDeployed('master-1'));

        FakeCheck::$subjects = [];
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['firing', 'resolved'], $this->notifier->sentFor('fake:a'));
    }

    public function test_no_quiet_window_starts_when_it_is_turned_off()
    {
        config(['horizon.alerts.suppress_after_deploy' => 0]);
        $this->onlyFakeCheck();

        event(new MasterSupervisorDeployed('master-1'));

        FakeCheck::$subjects = ['a'];
        $this->runChecks();

        $this->assertSame(['firing'], $this->notifier->sentFor('fake:a'));
    }

    public function test_an_undelivered_notification_is_retried_on_the_next_run()
    {
        $this->onlyFakeCheck();
        FakeCheck::$subjects = ['a'];

        $this->notifier->failing = true;
        $this->runChecks();
        $this->assertSame(['mail' => 'RuntimeException'], $this->states()['fake:a']->failedChannels);

        $this->notifier->failing = false;
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['firing', 'firing'], $this->notifier->sentFor('fake:a'));
        $this->assertSame('sent', $this->states()['fake:a']->status());
    }

    public function test_a_disabled_check_forgets_its_alerts_without_a_recovery()
    {
        $this->onlyFakeCheck();
        FakeCheck::$subjects = ['a'];
        $this->runChecks();

        config(['horizon.alerts.checks.fake.enabled' => false]);
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['firing'], $this->notifier->sentFor('fake:a'));
        $this->assertSame([], $this->states());
        $this->assertSame('check_stopped', app(AlertRepository::class)->history()[0]['ended']);
    }

    public function test_the_checks_run_once_per_interval_across_all_supervisors()
    {
        $this->onlyFakeCheck();

        (new RunAlertChecks(app(AlertManager::class)))->handle();
        (new RunAlertChecks(app(AlertManager::class)))->handle();

        $this->assertSame(1, FakeCheck::$runs);
    }

    public function test_custom_checks_are_registered_once()
    {
        $this->onlyFakeCheck();

        Horizon::alertCheck(FakeCheck::class);

        $this->assertArrayHasKey('fake', app(AlertManager::class)->checks());
        $this->assertSame(1, collect(app(AlertManager::class)->checks())->filter(fn ($check) => $check instanceof FakeCheck)->count());
    }
}
