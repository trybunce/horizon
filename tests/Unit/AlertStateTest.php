<?php

namespace Laravel\Horizon\Tests\Unit;

use Laravel\Horizon\Alerts\Alert;
use Laravel\Horizon\Alerts\AlertState;
use PHPUnit\Framework\TestCase;

class AlertStateTest extends TestCase
{
    public function test_nothing_happens_without_a_state_or_an_alert()
    {
        $this->assertSame([null, AlertState::NOTHING], AlertState::next(null, null, 1000, 0, 900));
    }

    public function test_an_alert_without_a_for_window_is_sent_at_once()
    {
        [$state, $action] = AlertState::next(null, $this->alert(), 1000, 0, 900);

        $this->assertSame(AlertState::SEND, $action);
        $this->assertSame(1000, $state->startedAt);
        $this->assertSame(1000, $state->firingAt);
    }

    public function test_an_alert_stays_pending_inside_its_for_window()
    {
        [$state, $action] = AlertState::next(null, $this->alert(), 1000, 120, 900);

        $this->assertSame(AlertState::NOTHING, $action);
        $this->assertSame('pending', $state->status());

        [$state, $action] = AlertState::next($state, $this->alert(), 1119, 120, 900);

        $this->assertSame(AlertState::NOTHING, $action);
        $this->assertSame('pending', $state->status());

        [$state, $action] = AlertState::next($state, $this->alert(), 1120, 120, 900);

        $this->assertSame(AlertState::SEND, $action);
        $this->assertSame(1000, $state->startedAt);
        $this->assertSame(1120, $state->firingAt);
    }

    public function test_a_pending_alert_that_clears_is_forgotten_without_a_recovery()
    {
        [$state] = AlertState::next(null, $this->alert(), 1000, 120, 900);

        $this->assertSame([null, AlertState::FORGET], AlertState::next($state, null, 1060, 120, 900));
    }

    public function test_a_sent_alert_repeats_once_its_cooldown_passed()
    {
        $state = $this->sent(1000);

        [$state, $action] = AlertState::next($state, $this->alert(), 1899, 0, 900);
        $this->assertSame(AlertState::NOTHING, $action);
        $this->assertSame('sent', $state->status());

        [$state, $action] = AlertState::next($state, $this->alert(), 1900, 0, 900);
        $this->assertSame(AlertState::REPEAT, $action);

        $state->notified(1900, ['mail']);

        [, $action] = AlertState::next($state, $this->alert(), 2799, 0, 900);
        $this->assertSame(AlertState::NOTHING, $action);
    }

    public function test_a_cooldown_of_zero_sends_only_once()
    {
        $state = $this->sent(1000, 0);

        [$state, $action] = AlertState::next($state, $this->alert(), 100000, 0, 0);

        $this->assertSame(AlertState::NOTHING, $action);
        $this->assertSame('sent', $state->status());
    }

    public function test_a_sent_alert_that_clears_resolves_and_keeps_how_long_it_lasted()
    {
        $state = $this->sent(1000);

        [$state, $action] = AlertState::next($state, null, 1300, 0, 900);

        $this->assertSame(AlertState::RESOLVE, $action);
        $this->assertSame('resolving', $state->status());
        $this->assertSame(300, $state->duration());
    }

    public function test_an_undelivered_recovery_is_retried_and_keeps_its_first_resolution_time()
    {
        [$state] = AlertState::next($this->sent(1000), null, 1300, 0, 900);

        [$state, $action] = AlertState::next($state, null, 1360, 0, 900);

        $this->assertSame(AlertState::RESOLVE, $action);
        $this->assertSame(1300, $state->resolvedAt);
    }

    public function test_an_alert_that_returns_before_its_recovery_went_out_carries_on_firing()
    {
        [$state] = AlertState::next($this->sent(1000), null, 1300, 0, 900);

        [$state, $action] = AlertState::next($state, $this->alert(), 1360, 0, 900);

        $this->assertSame(AlertState::NOTHING, $action);
        $this->assertSame('sent', $state->status());
        $this->assertNull($state->resolvedAt);
        $this->assertSame(1000, $state->startedAt);
    }

    public function test_an_acknowledged_alert_sends_no_reminders_but_still_resolves()
    {
        $state = $this->sent(1000);
        $state->acknowledge('taylor', 1010);

        [$state, $action] = AlertState::next($state, $this->alert(), 5000, 0, 900);
        $this->assertSame(AlertState::NOTHING, $action);

        [, $action] = AlertState::next($state, null, 5060, 0, 900);
        $this->assertSame(AlertState::RESOLVE, $action);
    }

    public function test_a_quiet_window_holds_back_a_due_alert_until_it_ends()
    {
        [$state, $action] = AlertState::next(null, $this->alert(), 1000, 0, 900, AlertState::QUIET);

        $this->assertSame(AlertState::NOTHING, $action);
        $this->assertSame('held', $state->status());

        [$state, $action] = AlertState::next($state, $this->alert(), 1060, 0, 900);

        $this->assertSame(AlertState::SEND, $action);
        $this->assertSame(1000, $state->startedAt);
    }

    public function test_a_quiet_window_does_not_make_a_reminder_due_early()
    {
        $state = $this->sent(1000);

        [$state, $action] = AlertState::next($state, $this->alert(), 1100, 0, 900, AlertState::QUIET);
        $this->assertSame(AlertState::NOTHING, $action);

        [, $action] = AlertState::next($state, $this->alert(), 1200, 0, 900);
        $this->assertSame(AlertState::NOTHING, $action);
    }

    public function test_a_quiet_window_never_holds_back_a_recovery()
    {
        $this->assertSame(AlertState::RESOLVE, AlertState::next($this->sent(1000), null, 1100, 0, 900, AlertState::QUIET)[1]);
    }

    public function test_an_alert_held_back_that_clears_is_forgotten()
    {
        [$state] = AlertState::next(null, $this->alert(), 1000, 0, 900, AlertState::QUIET);

        $this->assertSame([null, AlertState::FORGET], AlertState::next($state, null, 1060, 0, 900));
    }

    public function test_an_alert_still_firing_when_its_snooze_ends_is_sent_then()
    {
        $state = $this->sent(1000);

        [$state, $action] = AlertState::next($state, $this->alert(), 1100, 0, 900, AlertState::SNOOZED);
        $this->assertSame(AlertState::NOTHING, $action);
        $this->assertSame('held', $state->status());

        [, $action] = AlertState::next($state, $this->alert(), 1200, 0, 900);
        $this->assertSame(AlertState::REPEAT, $action);
    }

    public function test_a_snooze_does_not_bring_forward_a_pending_alert()
    {
        [$state, $action] = AlertState::next(null, $this->alert(), 1000, 300, 900, AlertState::SNOOZED);

        $this->assertSame(AlertState::NOTHING, $action);
        $this->assertSame('pending', $state->status());

        [, $action] = AlertState::next($state, $this->alert(), 1060, 300, 900);
        $this->assertSame(AlertState::NOTHING, $action);
    }

    public function test_an_undelivered_notification_stays_owed()
    {
        [$state, $action] = AlertState::next(null, $this->alert(), 1000, 0, 900);
        $this->assertSame(AlertState::SEND, $action);

        $state->undelivered(['mail' => 'TransportException']);

        [, $action] = AlertState::next($state, $this->alert(), 1060, 0, 900);
        $this->assertSame(AlertState::SEND, $action);
    }

    public function test_the_latest_details_of_the_alert_are_kept()
    {
        [$state] = AlertState::next($this->sent(1000), $this->alert('Wait is 200s'), 1060, 0, 900);

        $this->assertSame('Wait is 200s', $state->alert->summary);
    }

    public function test_a_state_survives_storage()
    {
        $state = $this->sent(1000);
        $state->acknowledge('taylor', 1010);

        $restored = AlertState::fromArray(json_decode(json_encode($state->toArray()), true));

        $this->assertEquals($state, $restored);
    }

    /**
     * Get an alert that was sent at the given time.
     *
     * @param  int  $time
     * @param  int  $cooldown
     * @return \Laravel\Horizon\Alerts\AlertState
     */
    protected function sent($time, $cooldown = 900)
    {
        [$state, $action] = AlertState::next(null, $this->alert(), $time, 0, $cooldown);

        $this->assertSame(AlertState::SEND, $action);

        return $state->notified($time, ['mail']);
    }

    /**
     * Make an alert.
     *
     * @param  string  $summary
     * @return \Laravel\Horizon\Alerts\Alert
     */
    protected function alert($summary = 'Wait is 100s')
    {
        return new Alert('queue_wait:redis:default', 'queue_wait', 'warning', 'Long wait on redis:default', $summary, ['wait' => 100]);
    }
}
