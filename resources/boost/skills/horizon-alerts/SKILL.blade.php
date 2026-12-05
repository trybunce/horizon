---
name: horizon-alerts
description: "Use this skill when the user wants to be alerted about Horizon or its queues: enabling Horizon alerts, choosing and tuning alert checks (queue wait, stalled or paused queues, failure rate, timeouts, crashes, memory, stranded locks, limiter drops, Horizon down), per-queue thresholds, delivering alerts by mail, Slack, SMS or webhook, routing by severity, writing custom checks, scheduling horizon:check, testing delivery with horizon:alert:test, and how alerts relate to the waits config and LongWaitDetected notifications. Do not use for configuring supervisors or the dashboard (use configuring-horizon), application monitoring outside Horizon, or generic Laravel notifications."
license: MIT
metadata:
  author: laravel
---
@php
/** @var \Laravel\Boost\Install\GuidelineAssist $assist */
@endphp
# Horizon Alerts

## Documentation

Alerts are specific to this Horizon build and are not covered by `search-docs`. The comments of the `alerts` option in `config/horizon.php` are the source of truth. For deeper guidance, read the relevant reference file before implementing:

- `references/checks.md` covers every check, its options, defaults and prerequisites
- `references/custom-checks.md` covers writing and registering your own checks

## How Alerts Work

A running master supervisor runs the checks every `interval` seconds (60), once across all servers. An alert is sent when its condition has held for the check's `for` seconds, repeated with "Still firing" at most once per `cooldown` (900, and 0 sends it once), and followed by a recovery that says how long it lasted. After a deploy, notifications are held for `suppress_after_deploy` seconds (300); recoveries are never held.

## Basic Usage

### Enable alerts and give them a destination

```ini
HORIZON_ALERTS=true
HORIZON_ALERT_SLACK=https://hooks.slack.com/services/...
HORIZON_ALERT_MAIL=ops@example.com
HORIZON_ALERT_SMS=15556667777
HORIZON_ALERT_WEBHOOK=https://alerts.example.com/horizon
```

Alerts go to every channel with a destination. An empty mail, Slack or SMS channel falls back to the route given to `Horizon::routeMailNotificationsTo()`, `routeSlackNotificationsTo()` or `routeSmsNotificationsTo()`. Slack and SMS use the same notification channels as Horizon's other notifications. A failing channel does not stop the others.

### Schedule `horizon:check` every minute

The `horizon_down` check cannot run inside the Horizon it watches, so it only runs from `horizon:check`. Schedule it in `routes/console.php`:

@boostsnippet("Schedule horizon:check", "php")
use Illuminate\Support\Facades\Schedule;

Schedule::command('horizon:check')->everyMinute();
@endboostsnippet

`horizon:check` runs every check, sends what is due, prints a table of the alerts, and exits with 1 while any alert is firing or a check failed, so it can also serve as a health probe.

### Test the delivery

```bash
{{ $assist->artisanCommand('horizon:alert:test --severity=critical') }}
```

It sends a test alert along the route of the given severity, ignoring `for`, cooldowns and quiet windows, and exits with 1 when no channel has a destination or a channel failed. Then run `{{ $assist->artisanCommand('horizon:alerts') }}` to see the firing alerts and the settings that do nothing.

### Route severities to channels

@boostsnippet("Severity Routes", "php")
'alerts' => [
    'routes' => [
        'critical' => ['slack', 'sms'],
        'warning' => ['slack'],
        'info' => ['mail'],
    ],
],
@endboostsnippet

A listed severity only goes to its listed channels that have a destination; a severity that is not listed goes to every channel. Every check accepts `severity` (`critical`, `warning` or `info`) to change its own, e.g. `'queue_paused' => ['for' => 900, 'severity' => 'info']`.

### Set thresholds per queue

@boostsnippet("Per-Queue Thresholds", "php")
'queue_wait' => [
    'enabled' => true,
    'for' => 60,
    'threshold' => 60,
    'queues' => [
        'redis:emails' => 300,
        'reports' => 0,
        'high,default' => 30,
    ],
],
@endboostsnippet

The `queues` overrides of `queue_wait`, `queue_not_draining` and `failure_rate` are keyed by queue or by pool (the comma-joined queues of a supervisor that does not balance them), with or without the connection. An entry for a queue beats one for its pool; otherwise the lowest threshold wins. An integer `0` turns the queue off, while the string `"0"` that `env()` returns is a threshold of 0.

### Send alerts to a webhook

The webhook receives a JSON `POST` with `webhook_headers` and a `webhook_timeout` (5 seconds); a non-2xx response counts as a failure. There is no signature, so authenticate it with a header such as `'webhook_headers' => ['Authorization' => 'Bearer '.env('HORIZON_ALERT_WEBHOOK_TOKEN')]`. The body is:

```json
{
    "application": "My App",
    "environment": "production",
    "state": "firing",
    "repeat": false,
    "seconds": 180,
    "alert": {
        "key": "queue_wait:redis:emails",
        "check": "queue_wait",
        "severity": "warning",
        "title": "...",
        "summary": "...",
        "context": {},
        "url": "https://example.com/horizon/dashboard"
    }
}
```

`state` is `firing` or `resolved`, and `repeat` is true for a "Still firing" reminder.

## Alerts, `waits` and LongWaitDetected

- `queue_wait` takes its threshold from its `queues` entry for the queue, then for the pool, then from `waits` by pool key such as `redis:high,default`, then from its own `threshold`. A `waits` entry for one queue of a multi-queue pool is ignored, and `horizon:alerts` warns about it.
- While `queue_wait` covers a pool, Horizon does not send its own `LongWaitDetected` notification for it. The `LongWaitDetected` event is still dispatched, so listeners of your own keep working.
- With alerts off, `queue_wait` disabled or the queue turned off with `0`, the `LongWaitDetected` notification goes out as before.

## Handling Firing Alerts

The Alerts screen (`/horizon/alerts`) shows the firing alerts, their history and every check with its settings. **Ack** stops the reminders until the alert recovers, **Snooze** holds an alert or a whole check for 15 minutes to a day, **Clear** forgets an alert without a recovery, and **Hold Notifications** opens a quiet window for planned work. From the command line, `horizon:alerts --history`, `--clear` and `--end-quiet-window` do the same.

## Verification

1. Run `{{ $assist->artisanCommand('horizon:alert:test') }}` for each routed severity and confirm every channel receives it
2. Run `{{ $assist->artisanCommand('horizon:alerts') }}` and fix the configuration warnings it prints
3. Run `{{ $assist->artisanCommand('horizon:check') }}` and confirm it exits with 0 while everything is healthy

## Common Pitfalls

- Alerts are off by default (`HORIZON_ALERTS=false`) and nothing is sent without a destination.
- `horizon_down` never fires unless `horizon:check` is scheduled. Without it, no check runs at all while every master supervisor is down.
- `worker_crash_loop` and `memory_restarts` need insights (`HORIZON_INSIGHTS=true`, then `horizon:terminate`); `stranded_lock` and `limiter_drop` need lock insights.
- `redis_memory_high` and `redis_eviction_policy` read the latest Redis insight sample, taken every `redis_insight.interval` seconds; `large_payloads` needs payload sizes and a `warn_bytes` above 0.
- Thresholds read from `env()` are strings: `"0"` is a threshold of 0, not off. Cast them or use an integer `0` to turn a queue off.
- The master supervisors load the configuration when they start, so run `{{ $assist->artisanCommand('horizon:terminate') }}` after changing the `alerts` options. `horizon:check` reads them on every run.
