<p align="center"><img width="373" height="60" src="/art/logo.svg" alt="Laravel Horizon"></p>

## Introduction

Horizon provides a beautiful dashboard and code-driven configuration for your Laravel powered Redis queues. Horizon allows you to easily monitor key metrics of your queue system such as job throughput, runtime, and job failures.

All of your worker configuration is stored in a single, simple configuration file, allowing your configuration to stay in source control where your entire team can collaborate.

<p align="center">
<img src="https://laravel.com/img/docs/horizon-example.png">
</p>

## About This Fork

This is Bunce's fork of [laravel/horizon](https://github.com/laravel/horizon), based on Horizon 5.52. It is a drop-in replacement: the package name, the `Laravel\Horizon` namespace, `config/horizon.php`, the `viewHorizon` gate, every `horizon:*` command and the `/horizon` dashboard work as before. Everything in the [official documentation](https://laravel.com/docs/horizon) still applies.

On top of upstream Horizon, the fork adds:

- [Job lifecycle logging](#job-lifecycle-logging), release reasons and previous attempt failures
- [Job state views and job actions](#job-state-views-and-job-actions): In Progress, Scheduled and Retries tabs, per-queue drill-down, delete, empty queue, Perform Now, bulk retry and stopping a running job
- [Job arguments and search](#job-arguments-and-search) with masking of secrets
- [Failure groups](#failure-groups): one row per bug, with bulk retry, forget and export
- [Queue pausing](#queue-pausing) from the dashboard, on every host
- [Moving and rescheduling jobs](#moving-and-rescheduling-jobs) between queues and connections
- [Weighted queues and front-of-queue dispatching](#weighted-queues-and-front-of-queue-dispatching)
- [Locks & Limits](#locks--limits): stranded unique locks, skipped dispatches and drop-in job middleware
- [Metrics, trends and wait times](#metrics-trends-and-wait-times)
- [Insights](#insights): job cost, worker fleet resources and restart reasons
- [Redis memory and payload sizes](#redis-memory-and-payload-sizes)
- [Prometheus metrics and a Grafana dashboard](#prometheus-and-grafana)
- [Alerts](#alerts) with 21 built-in checks, recovery messages and an Alerts screen
- [A Schedule screen](#schedule-screen) for scheduled tasks
- [A read-only MCP server](#mcp-server) for AI agents
- A dashboard that works on phones and tablets
- Laravel 10 and 11 support, which upstream dropped in 5.52

## Requirements

- PHP 8.2 or newer
- Laravel 10, 11, 12 or 13
- A Redis queue connection (`phpredis` or `predis`)
- The `pcntl` and `posix` PHP extensions

Some features need a newer Laravel version. See [Laravel version support](#laravel-version-support).

## Installation

Add the fork as a repository and require the `5.x-dev` version, which points to the `main` branch:

```bash
composer config repositories.horizon vcs https://github.com/trybunce/horizon
composer require "laravel/horizon:5.x-dev" -W
```

If the app does not use Horizon yet, run `php artisan horizon:install`. There are no assets to publish: the dashboard is served from the package.

Restart your workers so they run the new code:

```bash
php artisan horizon:terminate
```

Schedule the snapshot command (needed for metrics) and the check command (needed for alerts):

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::command('horizon:check')->everyMinute();
```

On Laravel 10, add the same two commands to `schedule()` in `app/Console/Kernel.php`.

Every new configuration key has a default, so an existing `config/horizon.php` keeps working. To see all new options, compare your file with [`config/horizon.php`](config/horizon.php) in this repository.

## Features

### Job Lifecycle Logging

Set `HORIZON_LOG_CHANNEL` to a log channel to log every transition a queued job makes. Logging is off when the value is empty.

Each line about a job starts with `[job:ID]` and carries structured context (`event`, `job_id`, `job`, `connection`, `queue`). The log level of each event is fixed, so the channel's own level controls the volume:

| Level | Events |
|---|---|
| `debug` | `job.pending`, `job.reserved`, `job.completed` |
| `info` | `job.released`, `job.migrated`, `job.retried`, `job.interrupted`, `job.debounced` |
| `warning` | `job.timed_out`, `job.reservation_expired`, `job.worker_lost`, `worker.supervisor_lost`, `master.already_running`, `queue.failed_over`, `unique_lock.*`, `job.rate_limited_dropped`, `job.overlap_dropped`, releases caused by an exception |
| `error` | `job.failed` |

`job.released` lines carry a release reason: `exception`, `released`, `interrupted`, or a middleware reason (`rate_limited`, `without_overlapping`, `exceptions_throttled`, `throttled_exception`).

When an attempt throws but the job will be retried, the failure is kept on the job and shown in a **Previous Attempts** panel. `attempt_exceptions` sets how many are kept per job (default `1`, `0` turns it off).

At start, `php artisan horizon` warns about every supervisor whose `timeout` is not below the `retry_after` of its connection, because long jobs can then run twice.

It also warns if another Horizon with the same host name already runs on this machine, for example one that somebody forgot to stop. Both then start all workers, and the jobs of dead workers are not put back on their queues while both run. Stop one of them with `kill PID`, which lets its running jobs finish. If a process manager runs one of them, stop the other one, because the first would come back. `horizon:terminate` stops both. Horizon starts all the same, in case you run two on purpose.

A supervisor `timeout` of `0` means no time limit. A worker that is scaled down then finishes its job first, however long that takes. A deploy does not wait for such a job: `horizon:terminate` waits no longer than the longest supervisor `timeout`. So prefer a real limit above your longest job.

### Job State Views and Job Actions

The Jobs screen has In Progress, Pending, Scheduled, Retries, Completed and Failed tabs. Scheduled shows delayed jobs that never ran, and Retries shows jobs that are waiting out a backoff after a failure. Each queue name opens the same tabs for that queue only (`/horizon/queues/{queue}`). The workload table shows pending, delayed and failed counts for each queue.

From the dashboard you can:

- delete a pending or delayed job, or empty a whole queue
- run a delayed job now (**Perform Now**)
- retry failed jobs one by one or in bulk
- stop a running job. The master on that host stops the worker only if the process is one of its own workers. The job comes back within a minute, and a cancel flag (`cancel_expires`, default 60 minutes) then fails it.

Deleting jobs, emptying a queue and `horizon:clear` also release the `ShouldBeUnique` locks of the removed jobs.

If a worker dies mid-job (for example during a deploy or out of memory), its job can no longer report back. The master on the same host sees that the worker process is gone and puts the job back on its queue within a minute.

- The lost run counts as an attempt. A job with no tries left goes to the Failed tab, where you can retry it. The **Previous Attempts** panel shows that the worker died.
- A job without a limit on its tries (no `tries` on the job or its supervisor, or a job with `retryUntil`) goes to the Failed tab once 3 workers died while they ran it. Without this, a job that always kills its worker would start again every minute. Runs that timed out do not count, so limit those with `maxExceptions` or `failOnTimeout`. With `attempt_exceptions` set to `0`, Horizon cannot tell them apart and counts them too.
- The overlap lock of the lost run is released too, if the job uses Horizon's [`WithoutOverlapping`](#locks--limits) middleware and `HORIZON_LOCK_INSIGHTS` is on. Any other overlap lock stays until it expires. The job then has to wait for it, or is dropped if it uses `dontRelease()`.
- Set `HORIZON_RELEASE_LOST_JOBS=false` if several servers or containers share one host name. A master only sees the processes of its own server or container, so it would run a job twice that still runs on another one.
- Nothing is put back while two Horizons with the same host name run, because one may not see the processes of the other.

The jobs of a host that is gone for good have no master to do this, and neither have jobs that ran before the host name of the machine changed (macOS changes it on its own when the network changes). A job also looks alive if another process now uses the process ID of its worker, which can happen after a restart of the server or container. Laravel puts these jobs back when the `retry_after` of their connection runs out, so keep `retry_after` short, but always above your longest job. Until then the In Progress tab shows them. It marks a job **Stale** once Laravel no longer has it reserved, or once it has been reserved longer than `retry_after`. Stop is refused for stale jobs, and **Clear stale** (or `php artisan horizon:clear-stale-reserved --dry-run`) removes the entries.

If a supervisor is killed (for example out of memory), its workers stop on their own, so they do not go on next to the workers of the new supervisor. A worker ends its job first and then takes no new one. Nobody reads its output any more, so a job that logs to `stderr` fails. An idle worker is gone after the `sleep` seconds of its supervisor at the latest, plus the `block_for` of its connection. It still runs a job that comes during this `block_for`, and with a `block_for` of `0` it waits for one. The new supervisor counts the old workers that are still there. So it starts with fewer workers and adds the others as fast as `balanceMaxShift` and `balanceCooldown` allow.

### Job Arguments and Search

Horizon stores the arguments of each job when it is dispatched and shows them in the job list and in an **Arguments** panel. The queued payload does not change.

- Eloquent models are stored as class and key.
- Nested objects are read for public properties only.
- Any value whose name contains an entry of `job_arguments.hidden` is stored as `[hidden]`. The default list covers names such as `password`, `secret`, `token`, `api_key`, `authorization`, `card_number`, `cvv`, `private_key`, `bearer`, `cookie` and `session`. Matching ignores case and separators. Your own list replaces the default.
- `max_depth`, `max_items`, `max_string` and `max_length` limit the stored size.
- Jobs that implement `ShouldBeEncrypted` get no arguments.
- `HORIZON_JOB_ARGUMENTS=false` turns it off.

The search box on the job lists searches arguments as well as class names:

```text
SendInvoice                  class name, argument name or argument value
checkout_id: 3               argument checkoutId, checkout_id or checkout.id equal to 3 (never 30)
email: acme                  substring match for text values
name: "Ada Lovelace"         quoted values
SendInvoice checkout_id: 3   every term must match
```

`HORIZON_AUTO_TAGS=false` stops Horizon from tagging jobs with the Eloquent models they carry. Tags from a `tags()` method still work.

### Failure Groups

Horizon groups failed jobs that fail for the same reason. A group is the job class, the exception class, the exception message with changing parts (numbers, UUIDs, emails, URLs, paths, quoted text) replaced, and the first stack frame in your own code. One bug then shows as one row, however many jobs it failed.

On the Failed screen, switch from **Jobs** to **Groups** to see each group with its count, first and last seen time, queues and a sparkline of the day. A group page shows the latest stack trace and the group's jobs. From there you can:

- **Retry** every job in the group (optionally only those that failed since a time). The retries are dispatched by a queued job, in chunks.
- **Forget** every job in the group. This deletes them from Horizon and from the `failed_jobs` table and cannot be undone.
- **Resolve** the group. If the same failure happens again, the group reopens as a regression.
- **Export** failed jobs as CSV or JSON, filtered by group, job, queue or time. Exports contain the masked arguments, never the raw payload.

```bash
php artisan horizon:failures                                   # list groups (--job, --queue, --state)
php artisan horizon:failures:retry {fingerprint} --since="1 hour ago" --dry-run
php artisan horizon:failures:forget {fingerprint} --dry-run
```

`HORIZON_FAILURE_GROUPS=false` turns grouping off. `failure_groups.normalizers` adds your own message patterns (for example `'/order #\w+/i' => 'order #{id}'`), and `failure_groups.max_groups` (default 5000) limits how many groups are kept. Group data expires with `trim.failed`.

### Queue Pausing

- **All masters:** the Pause button on the dashboard status tile (or `POST /horizon/api/pause`) sends a command through Redis to every master, on every host. `horizon:pause` still works on the local host only.
- **One queue:** the Pause button next to a queue uses Laravel's own queue pause (Laravel 12.40 or newer, with a shared cache store). The autoscaler does not add processes to a paused queue.
- **All queues:** on Laravel 13.25 or newer the dashboard shows Laravel's pause-all switch and lets you lift it.

### Moving and Rescheduling Jobs

Move waiting jobs from one queue to another, also to a queue on another Redis connection. This drains a stuck queue without losing jobs.

- In the queue drill-down, **Move jobs** opens a dialog: choose the target queue, ready or delayed jobs (or both), an optional class or search filter and a limit, preview the count, then confirm.
- Ready jobs keep their order and delayed jobs keep their run time. Job records and indexes follow the moved jobs.
- On one connection a move is atomic. Across connections or on Redis Cluster, each job is copied first and removed second, so a crash can duplicate a job but never lose one.
- The response warns when no supervisor serves the target queue.

Change when a delayed job runs with **Reschedule** on the Scheduled and Retries tabs or on the job page. A time in the past runs the job now.

```bash
php artisan horizon:move broadcasts broadcasts-backup --source=both --class=SendBroadcast --dry-run
php artisan horizon:move broadcasts broadcasts-overflow --to-connection=long-processing-redis --limit=5000
php artisan horizon:reschedule {id} 2026-12-24T09:00:00Z   # or a number of seconds from now
```

Without `--limit`, a move takes up to 1000 jobs (at most 10000). `move.chunk` and `move.max_scan` control how jobs are read during a move. Every move and reschedule is logged with the user who did it.

### Weighted Queues and Front-of-Queue Dispatching

With `balance` set to `false`, a supervisor normally takes jobs from its queues strictly from left to right. `queueWeights` makes the order proportional instead, so busy high-priority queues cannot starve the others:

```php
'supervisor-1' => [
    'connection' => 'redis',
    'queue' => ['high', 'default', 'low'],
    'balance' => false,
    'queueWeights' => ['high' => 3, 'default' => 2], // "low" gets weight 1
],
```

On each poll the worker draws the queue order by weight. With `block_for`, a worker checks all its queues first and then waits on all of them at once. Weights with `balance` set to `simple` or `auto` throw an exception, because each queue then has its own pool.

To push one urgent job to the head of its queue, add the `Laravel\Horizon\InteractsWithFrontOfQueue` trait to the job:

```php
ProcessPodcast::dispatch($podcast)->onFront();
```

This works for jobs without a delay on Redis queues.

### Locks & Limits

The **Locks & Limits** screen (`/horizon/locks`) shows what holds jobs back without failing them:

- held `ShouldBeUnique` and `WithoutOverlapping` locks, with flags for stranded locks (the job is gone but the lock is still held)
- dispatches skipped because a unique lock was held
- debounced jobs (Laravel 13.6 or newer)
- jobs released or dropped by rate limiters and throttles

Release one lock from the screen, or select several and use **Release Selected**. The confirmation tells how many of them are still in use by a waiting or running job. To release every stranded lock, use **Release Stranded** or:

```bash
php artisan horizon:release-stranded-locks --dry-run
php artisan horizon:release-stranded-locks
```

Every release is owner-checked, so a lock that a newer dispatch took is never released. A selected lock that changed hands in the meantime is skipped.

- `HORIZON_RELEASE_STRANDED_UNIQUE_LOCKS` (default `true`): releases the lock of a `ShouldBeUniqueUntilProcessing` job that fails before it starts, for example when it is picked up after its `retryUntil()` deadline. Such failures get a clear `RetryWindowExpired` exception.
- `HORIZON_LOCK_INSIGHTS` (default `true`): stores the data for the screen. `false` stores nothing.
- Skipped dispatches are counted automatically on Laravel 13.25 or newer. On older versions, add the `Laravel\Horizon\Locks\TracksSkippedDispatches` trait to the job.

To see rate limiter, throttle and overlap data, import the drop-in middleware from `Laravel\Horizon\Middleware` instead of `Illuminate\Queue\Middleware`. They behave like the framework classes:

```php
use Laravel\Horizon\Middleware\RateLimited;          // also RateLimitedWithRedis
use Laravel\Horizon\Middleware\ThrottlesExceptions;  // also ThrottlesExceptionsWithRedis
use Laravel\Horizon\Middleware\WithoutOverlapping;
```

### Metrics, Trends and Wait Times

- The metrics screen has aggregate charts across all queues and jobs, and a sortable table with throughput, runtime, wait and failures.
- Runtime and wait are moving averages (`metrics.ema_alpha`, default `0.05`). Failures, timeouts and releases are counted per job class and queue, with running totals that never reset.
- Each queue shows two wait times: **actual** (age of the oldest waiting job) and **expected** (average wait of recent jobs).
- Trend charts show workload, wait and failures over time. `trends.interval` (minutes per point, default `15`) and `trends.retention` (hours, default `24`) control them. The master process records them, so no extra command is needed.

### Insights

Set `HORIZON_INSIGHTS=true`, then run `php artisan horizon:terminate`.

- Peak memory, heap growth and CPU time per job class and queue. Each worker's first job is left out by default (`insights.skip_first_job`).
- Memory and CPU of the whole worker fleet, sampled every 10 seconds, and workers per queue over time.
- Why workers were replaced: `memory`, `timed_out`, `max_jobs`, `max_time` or `crashed`.

Supervisor and master memory against their limits is always shown on the dashboard and in `php artisan horizon:supervisors`. A `memory` limit with a unit, such as `"512M"`, is supported.

### Redis Memory and Payload Sizes

The **Redis** screen (`/horizon/redis`) shows how much memory Horizon and your queues use, and which jobs carry large payloads.

- **Redis servers:** for each Redis server Horizon uses, memory used against `maxmemory`, the eviction policy, fragmentation, evicted keys and trends. The eviction policy check matters: `allkeys-*` policies can evict queued jobs, and `volatile-*` policies can evict Horizon's job records.
- **Horizon keys:** a bounded sample of Horizon's keys grouped by family (job records, tags, metrics, trends, locks and more), and the size in bytes of each queue.
- **Payload sizes:** per job class and queue, the number of payloads, average and largest size, and how many were over `payloads.warn_bytes` (default 256 KB). Large payloads are also logged as `job.payload_large`.

The master process samples Redis every `redis_insight.interval` seconds (default 300). The sample is limited by `max_keys` (2000) and `time_budget_ms` (500). If your Redis provider blocks a command such as `MEMORY USAGE`, that part shows as unavailable. Payload sizes are recorded in the pipeline Horizon already sends when a job is pushed, so there is no extra round trip; `payloads.sample_rate` records only a share of pushes.

`HORIZON_REDIS_INSIGHT=false` and `HORIZON_PAYLOAD_SIZES=false` turn the two parts off.

### Prometheus and Grafana

Set `HORIZON_PROMETHEUS_ENABLED=true` to serve metrics in Prometheus text format at `/horizon/prometheus`. When it is off, the route does not exist.

- The endpoint has no login. An IP allowlist protects it: `HORIZON_PROMETHEUS_ALLOWED_IPS` (default `127.0.0.1,::1`; IPv4, IPv6, CIDR ranges and `*` are accepted). Behind a proxy or load balancer, configure trusted proxies, or every request seems to come from the proxy.
- `HORIZON_PROMETHEUS_PATH`, `HORIZON_PROMETHEUS_DOMAIN` and `HORIZON_PROMETHEUS_PREFIX` (default `horizon`) change the route and the metric names. `prometheus.middleware` adds middleware after the allowlist.
- Counters never go down across snapshots, so `rate()` and `increase()` work. The job label is `job_class`.
- Redis insight and failure groups add `horizon_redis_used_memory_bytes`, `horizon_redis_maxmemory_bytes`, `horizon_redis_evicted_keys_total`, `horizon_job_payload_bytes_max` and `horizon_failure_groups`.

Import the bundled Grafana dashboard:

```bash
php artisan vendor:publish --tag=horizon-grafana
```

This writes `grafana/horizon-dashboard.json` and a short README with a sample scrape configuration.

### Alerts

Set `HORIZON_ALERTS=true` and schedule `horizon:check` every minute (see [Installation](#installation)). Alerts go to mail, Slack, SMS (Vonage) and a JSON webhook:

```dotenv
HORIZON_ALERTS=true
HORIZON_ALERT_MAIL=ops@example.com
HORIZON_ALERT_SLACK=https://hooks.slack.com/services/...
HORIZON_ALERT_SMS=+2348000000000
HORIZON_ALERT_WEBHOOK=https://example.com/horizon-alerts
```

An empty channel falls back to `Horizon::routeMailNotificationsTo()`, `routeSlackNotificationsTo()` and `routeSmsNotificationsTo()`. `alerts.routes` sends each severity (`critical`, `warning`, `info`) to chosen channels only.

Built-in checks:

| Check | Reports |
|---|---|
| `horizon_down` | No master supervisor is running |
| `queue_wait` | The oldest job waited longer than its `waits` threshold. It replaces the long-wait notification for the queues it covers. |
| `queue_stalled` | Jobs wait and workers are assigned, but nothing finishes |
| `queue_not_draining` | The backlog keeps growing and the time to clear rises |
| `queue_paused` | A master, supervisor or queue stayed paused |
| `failure_rate` | Many failures on one queue or job class (count or percent) |
| `failure_group_new` | A new failure group appeared, or a resolved one failed again |
| `misconfiguration` | A supervisor `timeout` is not below its connection `retry_after` |
| `unserved_queue` | Jobs wait on a queue that no supervisor serves |
| `supervisor_out_of_memory`, `master_out_of_memory` | A process went over its memory limit |
| `process_launch_failed` | A worker process could not start |
| `worker_crash_loop` | Workers keep dying without a reason (needs insights) |
| `memory_restarts` | Workers keep restarting at their memory limit (needs insights) |
| `job_timeout` | One job class keeps timing out |
| `reservation_expired` | A job was still running when `retry_after` ran out, so it will run twice |
| `stranded_lock` | A unique or overlap lock outlived its job |
| `limiter_drop` | Rate limiters or throttles dropped jobs |
| `redis_memory_high` | Redis used 85% or more of its `maxmemory` |
| `redis_eviction_policy` | The Redis eviction policy can delete queued jobs or Horizon's data |
| `large_payloads` | Many payloads were over `payloads.warn_bytes` in the last hour |

Each check accepts `enabled`, `for` (seconds the condition must hold before anyone is told), `threshold`, `window`, `severity` and `cooldown`, plus per-queue or per-job overrides. `alerts.cooldown` (default 900 seconds) repeats a still-firing alert, every alert sends a recovery message, and `alerts.suppress_after_deploy` (default 300 seconds) holds notifications back after a deploy.

```bash
php artisan horizon:alert:test                      # send a test alert to every channel
php artisan horizon:alert:test --severity=critical  # test one severity's route
php artisan horizon:alerts                          # what is firing now
php artisan horizon:alerts --history
php artisan horizon:alerts --end-quiet-window
php artisan horizon:check                           # exits non-zero when a check is unhappy
```

The **Alerts** screen (`/horizon/alerts`) lists firing alerts, history and the effective settings of each check, and lets you ack, snooze, clear or open a quiet window. Add your own checks by extending `Laravel\Horizon\Alerts\Checks\Check` and registering them with `Horizon::alertCheck(MyCheck::class)`.

### Schedule Screen

The **Schedule** screen (`/horizon/schedule`) shows every scheduled task with its last 30 runs: ran, failed, skipped, paused or missed, with duration, exit code and host. It needs no setup: the screen fills in on the next `schedule:run` or `schedule:work`.

- **Pause** holds a task on every scheduler and survives deploys.
- **Run now** queues the task on `HORIZON_SCHEDULE_CONNECTION` and `HORIZON_SCHEDULE_QUEUE` (app defaults when empty; `sync` is refused).
- Task metrics appear on the metrics screen.
- `HORIZON_SCHEDULE=false` turns the screen and recording off.

Test your whole schedule in your test suite:

```php
use Laravel\Horizon\Horizon;

public function test_the_schedule_is_valid(): void
{
    Horizon::assertScheduleIsValid();
}
```

It catches invalid cron expressions and timezones, unknown commands and job classes, and tasks that cannot be told apart.

### MCP Server

Install [`laravel/mcp`](https://github.com/laravel/mcp) (Laravel 11.45 or newer, or 12.41 or newer) to register a read-only MCP server named `horizon`. Its tools are `queue-overview`, `list-supervisors`, `list-jobs`, `get-job`, `get-metrics`, `get-trends`, `list-batches`, `get-batch`, `list-failure-groups` and `get-redis-insight`. They never return raw payloads, only the masked arguments.

```bash
composer require --dev laravel/mcp
php artisan mcp:start horizon        # local stdio server
php artisan mcp:inspector horizon    # try the tools
```

An HTTP endpoint for remote agents is off by default. Turn it on with `HORIZON_MCP_WEB_ENABLED=true` and protect it with token middleware in `mcp.web.middleware`; requests must also pass the `viewHorizon` gate. In the `local` environment the route is only registered when `HORIZON_MCP_WEB_ALLOW_LOCAL=true`. `HORIZON_MCP_ENABLED=false` turns the server off completely.

The package also ships Laravel Boost guidelines and the `configure-horizon` and `horizon-alerts` skills.

## Environment Variables

| Variable | Default | Purpose |
|---|---|---|
| `HORIZON_LOG_CHANNEL` | empty (off) | Log channel for job lifecycle events |
| `HORIZON_JOB_ARGUMENTS` | `true` | Capture and search job arguments |
| `HORIZON_FAILURE_GROUPS` | `true` | Group failed jobs by failure |
| `HORIZON_AUTO_TAGS` | `true` | Tag jobs with the Eloquent models they carry |
| `HORIZON_RELEASE_STRANDED_UNIQUE_LOCKS` | `true` | Release locks of unique jobs that fail before they start |
| `HORIZON_RELEASE_LOST_JOBS` | `true` | Put the jobs of dead workers back on their queue within a minute |
| `HORIZON_LOCK_INSIGHTS` | `true` | Data for the Locks & Limits screen |
| `HORIZON_INSIGHTS` | `false` | Job cost, fleet resources and restart reasons |
| `HORIZON_REDIS_INSIGHT` | `true` | Redis memory, eviction policy and key sampling |
| `HORIZON_PAYLOAD_SIZES` | `true` | Record payload sizes at push |
| `HORIZON_PROMETHEUS_ENABLED` | `false` | Prometheus endpoint |
| `HORIZON_PROMETHEUS_ALLOWED_IPS` | `127.0.0.1,::1` | IP allowlist for the Prometheus endpoint |
| `HORIZON_PROMETHEUS_PATH` / `_DOMAIN` / `_PREFIX` | Horizon path, Horizon domain, `horizon` | Prometheus route and metric names |
| `HORIZON_ALERTS` | `false` | Alert engine |
| `HORIZON_ALERT_MAIL` / `_SLACK` / `_SMS` / `_WEBHOOK` | empty | Alert destinations |
| `HORIZON_SCHEDULE` | `true` | Schedule screen and recording |
| `HORIZON_SCHEDULE_CONNECTION` / `_QUEUE` | app defaults | Where Run now queues tasks |
| `HORIZON_MCP_ENABLED` | `true` | MCP server (when `laravel/mcp` is installed) |
| `HORIZON_MCP_WEB_ENABLED` | `false` | MCP over HTTP |
| `HORIZON_MCP_WEB_ALLOW_LOCAL` | `false` | Allow MCP over HTTP in the `local` environment |
| `HORIZON_MCP_PATH` / `_DOMAIN` | Horizon path + `/mcp`, Horizon domain | MCP route |

Other new options, such as `attempt_exceptions`, `cancel_expires`, `job_arguments`, `trends`, `metrics.ema_alpha`, `trim.delayed`, `trim.reserved`, `failure_groups`, `payloads`, `redis_insight`, `move` and the alert checks, are in [`config/horizon.php`](config/horizon.php) with comments.

## Laravel Version Support

All features work on Laravel 10 to 13, except these:

| Feature | Needs |
|---|---|
| Pausing one queue | Laravel 12.40 |
| Pause-all switch | Laravel 13.25 |
| Automatic skipped-dispatch tracking | Laravel 13.25 (older versions: `TracksSkippedDispatches` trait) |
| Debounced jobs | Laravel 13.6 |
| Interrupted-job logging | Laravel 13.7 |
| MCP server | `laravel/mcp`: Laravel 11.45 or 12.41 |

## Security Notes

- Everyone who passes the `viewHorizon` gate can also delete jobs, empty queues, pause queues, stop jobs, release locks and run scheduled tasks. Keep the gate narrow. In the `local` environment Horizon lets everyone in.
- Argument masking only affects the stored arguments. The job's **Data** panel still shows the serialized payload, as in upstream Horizon. Keep secrets out of job payloads.
- The Prometheus endpoint has no login and relies on the IP allowlist.
- The MCP HTTP endpoint is off by default, and the `viewHorizon` gate protects it.
- Forgetting a failure group deletes its jobs from the `failed_jobs` table for good. Moving jobs and forgetting groups are, like the other dashboard actions, open to everyone who passes the `viewHorizon` gate.

## Going Back to Upstream Horizon

Remove the repository entry, require upstream again and restart the workers:

```bash
composer config --unset repositories.horizon
composer require laravel/horizon:^5.52 -W
php artisan horizon:terminate
```

The fork adds no database tables. Its extra Redis keys expire on their own, and upstream Horizon ignores the extra configuration keys.

## Official Documentation

Documentation for Horizon can be found on the [Laravel website](https://laravel.com/docs/horizon).

## Contributing

Thank you for considering contributing to Horizon! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions). Changes that only concern this fork go to [trybunce/horizon](https://github.com/trybunce/horizon).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

Please review [our security policy](https://github.com/laravel/horizon/security/policy) on how to report security vulnerabilities.

## License

Laravel Horizon is open-sourced software licensed under the [MIT license](LICENSE.md).
