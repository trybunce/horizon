<?php

namespace Laravel\Horizon\Alerts;

class AlertState
{
    /**
     * Nothing needs to be sent.
     */
    const NOTHING = 'nothing';

    /**
     * Send the first notification of this firing.
     */
    const SEND = 'send';

    /**
     * Send a "Still firing" reminder.
     */
    const REPEAT = 'repeat';

    /**
     * Send the recovery, then forget the alert.
     */
    const RESOLVE = 'resolve';

    /**
     * Forget the alert without a recovery, as nobody was told it fired.
     */
    const FORGET = 'forget';

    /**
     * Notifications are held back by the quiet window after a deploy.
     */
    const QUIET = 'quiet';

    /**
     * Notifications are held back because someone snoozed the alert or its check.
     */
    const SNOOZED = 'snoozed';

    /**
     * The latest details the check reported.
     *
     * @var \Laravel\Horizon\Alerts\Alert
     */
    public $alert;

    /**
     * When the check first reported the condition.
     *
     * @var int
     */
    public $startedAt;

    /**
     * When the condition had held for the check's "for" seconds.
     *
     * @var int|null
     */
    public $firingAt;

    /**
     * When the first notification of this firing went out.
     *
     * @var int|null
     */
    public $sentAt;

    /**
     * When the latest notification went out.
     *
     * @var int|null
     */
    public $notifiedAt;

    /**
     * The number of notifications sent for this firing.
     *
     * @var int
     */
    public $notifications = 0;

    /**
     * Indicates a notification was due but held back or undelivered, so it goes out as soon as it can.
     *
     * @var bool
     */
    public $owed = false;

    /**
     * Why notifications are held back right now (quiet or snoozed), if they are.
     *
     * @var string|null
     */
    public $held;

    /**
     * The user who acknowledged the alert.
     *
     * @var string|null
     */
    public $acknowledgedBy;

    /**
     * When the alert was acknowledged.
     *
     * @var int|null
     */
    public $acknowledgedAt;

    /**
     * When the condition cleared, while its recovery waits to be delivered.
     *
     * @var int|null
     */
    public $resolvedAt;

    /**
     * The channels the latest notification went to.
     *
     * @var array<int, string>
     */
    public $channels = [];

    /**
     * The channels the latest notification failed on, with the error.
     *
     * @var array<string, string>
     */
    public $failedChannels = [];

    /**
     * Create a new alert state.
     *
     * @param  \Laravel\Horizon\Alerts\Alert  $alert
     * @param  int  $startedAt
     * @return void
     */
    public function __construct(Alert $alert, $startedAt)
    {
        $this->alert = $alert;
        $this->startedAt = (int) $startedAt;
    }

    /**
     * Decide what happens to an alert on this run of its check.
     *
     * Returns the new state, or null once the alert is gone, and what to send. The caller
     * marks the notification as delivered (notified) or not (undelivered) after sending.
     *
     * @param  self|null  $state  What we knew after the previous run, or null for a new condition.
     * @param  \Laravel\Horizon\Alerts\Alert|null  $alert  What the check reports now, or null if it no longer does.
     * @param  int  $now
     * @param  int|float  $for  How long the condition must hold before anyone is told.
     * @param  int|float  $cooldown  How long between "Still firing" reminders; 0 sends only once.
     * @param  string|null  $hold  Why notifications are held back right now: quiet, snoozed or null.
     * @return array{0: static|null, 1: string}
     */
    public static function next(?self $state, ?Alert $alert, $now, $for, $cooldown, $hold = null)
    {
        $state = $state ? clone $state : null;

        // 1. The check no longer reports the condition, so it has recovered...
        if (is_null($alert)) {
            if (is_null($state)) {
                return [null, static::NOTHING];
            }

            // Nobody was told it fired, so nobody needs to hear that it recovered...
            if (! $state->wasSent()) {
                return [null, static::FORGET];
            }

            // A recovery is never held back: not by an acknowledgement, a snooze or a quiet window...
            $state->resolvedAt ??= (int) $now;

            return [$state, static::RESOLVE];
        }

        // 2. The condition is reported. A new one starts its clock; a known one keeps it, even
        //    when it comes back before its recovery could be delivered...
        if (is_null($state)) {
            $state = new static($alert, $now);
        } else {
            $state->alert = $alert;
            $state->resolvedAt = null;
        }

        // 3. Pending: the condition has not held for long enough yet...
        if ($now - $state->startedAt < $for) {
            return [$state, static::NOTHING];
        }

        $state->firingAt ??= (int) $now;

        // 4. Acknowledged: someone is on it, so no more notifications until it recovers...
        if (! is_null($state->acknowledgedAt)) {
            $state->held = null;

            return [$state, static::NOTHING];
        }

        // 5. A notification is due when nobody was told yet, one is owed, or the cooldown passed...
        $due = ! $state->wasSent()
            || $state->owed
            || ($cooldown > 0 && $now - $state->notifiedAt >= $cooldown);

        // 6. Held: remember what is owed. A snooze always sends once it ends, if still firing...
        if (! is_null($hold)) {
            $state->held = $hold;
            $state->owed = $due || $hold === static::SNOOZED;

            return [$state, static::NOTHING];
        }

        $state->held = null;

        if (! $due) {
            return [$state, static::NOTHING];
        }

        // 7. Send: the first notification, or a "Still firing" reminder...
        return [$state, $state->wasSent() ? static::REPEAT : static::SEND];
    }

    /**
     * Record a notification that was delivered.
     *
     * @param  int  $now
     * @param  array<int, string>  $channels
     * @param  array<string, string>  $failed
     * @return $this
     */
    public function notified($now, array $channels, array $failed = [])
    {
        $this->sentAt ??= (int) $now;
        $this->notifiedAt = (int) $now;
        $this->notifications++;
        $this->owed = false;
        $this->channels = $channels;
        $this->failedChannels = $failed;

        return $this;
    }

    /**
     * Record a notification that could not be delivered, so it is tried again on the next run.
     *
     * @param  array<string, string>  $failed
     * @return $this
     */
    public function undelivered(array $failed)
    {
        $this->owed = true;
        $this->failedChannels = $failed;

        return $this;
    }

    /**
     * Acknowledge the alert, which stops its notifications until it recovers.
     *
     * @param  string  $user
     * @param  int  $now
     * @return $this
     */
    public function acknowledge($user, $now)
    {
        $this->acknowledgedBy = (string) $user;
        $this->acknowledgedAt = (int) $now;

        return $this;
    }

    /**
     * Determine if anyone was told the alert fired.
     *
     * @return bool
     */
    public function wasSent()
    {
        return ! is_null($this->sentAt);
    }

    /**
     * Get the status of the alert: pending, held, sent or resolving.
     *
     * An alert that is due but whose notification could not be delivered yet stays pending.
     *
     * @return string
     */
    public function status()
    {
        return match (true) {
            ! is_null($this->resolvedAt) => 'resolving',
            ! is_null($this->held) && ! is_null($this->firingAt) => 'held',
            $this->wasSent() => 'sent',
            default => 'pending',
        };
    }

    /**
     * Get how long the condition lasted, or has lasted until the given time.
     *
     * @param  int|null  $now
     * @return int
     */
    public function duration($now = null)
    {
        return max(0, (int) ($this->resolvedAt ?? $now ?? $this->startedAt) - $this->startedAt);
    }

    /**
     * Create a state from its array form.
     *
     * @param  array  $state
     * @return static
     */
    public static function fromArray(array $state)
    {
        $time = fn ($key) => isset($state[$key]) ? (int) $state[$key] : null;

        $instance = new static(Alert::fromArray((array) ($state['alert'] ?? [])), $state['started_at'] ?? 0);

        $instance->firingAt = $time('firing_at');
        $instance->sentAt = $time('sent_at');
        $instance->notifiedAt = $time('notified_at');
        $instance->acknowledgedAt = $time('acknowledged_at');
        $instance->resolvedAt = $time('resolved_at');
        $instance->notifications = (int) ($state['notifications'] ?? 0);
        $instance->owed = (bool) ($state['owed'] ?? false);
        $instance->held = $state['held'] ?? null;
        $instance->acknowledgedBy = $state['acknowledged_by'] ?? null;
        $instance->channels = (array) ($state['channels'] ?? []);
        $instance->failedChannels = (array) ($state['failed_channels'] ?? []);

        return $instance;
    }

    /**
     * Get the array form of the state.
     *
     * @return array
     */
    public function toArray()
    {
        return [
            'alert' => $this->alert->toArray(),
            'status' => $this->status(),
            'started_at' => $this->startedAt,
            'firing_at' => $this->firingAt,
            'sent_at' => $this->sentAt,
            'notified_at' => $this->notifiedAt,
            'notifications' => $this->notifications,
            'owed' => $this->owed,
            'held' => $this->held,
            'acknowledged_by' => $this->acknowledgedBy,
            'acknowledged_at' => $this->acknowledgedAt,
            'resolved_at' => $this->resolvedAt,
            'channels' => $this->channels,
            'failed_channels' => $this->failedChannels,
        ];
    }
}
