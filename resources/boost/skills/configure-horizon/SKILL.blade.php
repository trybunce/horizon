---
name: configuring-horizon
description: "Use this skill whenever the user mentions Horizon by name in a Laravel context. Covers the full Horizon lifecycle: installing Horizon (horizon:install, Sail setup), configuring config/horizon.php (supervisor blocks, queue assignments, balancing strategies, minProcesses/maxProcesses, weighted queues, front-of-queue dispatch), fixing the dashboard (authorization via Gate::define viewHorizon, blank metrics, horizon:snapshot scheduling), pausing and resuming masters, supervisors and queues, dashboard job actions (delete, run now, retry, stop, empty queue), job arguments and search, the Locks & Limits screen and its drop-in job middleware, job lifecycle logging, metrics, trends, insights, Prometheus export, the Schedule screen, payload sizes and Redis memory insight, the read-only MCP server, and troubleshooting production issues (worker crashes, timeout chain ordering, LongWaitDetected notifications, waits config). Also covers job tagging and silencing. For alert checks and their delivery, use the horizon-alerts skill. Do not use for generic Laravel queues without Horizon, SQS or database drivers, standalone Redis setup, Linux supervisord, Telescope, or job batching."
license: MIT
metadata:
  author: laravel
---
@php
/** @var \Laravel\Boost\Install\GuidelineAssist $assist */
@endphp
# Horizon Configuration

## Documentation

Use `search-docs` for detailed Horizon patterns and documentation covering configuration, supervisors, balancing, dashboard authorization, tags, notifications, metrics, and deployment.

This Horizon build adds features that the official documentation does not cover. For those, the comments in `config/horizon.php` and the reference files below are the source of truth.

For deeper guidance on specific topics, read the relevant reference file before implementing:

- `references/supervisors.md` covers supervisor blocks, balancing strategies, multi-queue setups, and auto-scaling
- `references/queue-priority.md` covers weighted queues (`queueWeights`) and dispatching jobs to the front of a queue
- `references/pausing.md` covers pausing and resuming masters, supervisors, single queues and all queues
- `references/job-actions.md` covers deleting, running, retrying and stopping jobs and emptying queues from the dashboard
- `references/job-arguments.md` covers the captured job arguments, masking, and the job search syntax
- `references/locks-and-limits.md` covers the Locks & Limits screen, the drop-in job middleware, and stranded locks
- `references/logging.md` covers the job lifecycle log channel and previous attempt failures
- `references/notifications.md` covers LongWaitDetected alerts, notification routing, and the `waits` config
- `references/tags.md` covers job tagging, dashboard filtering, and silencing noisy jobs
- `references/metrics.md` covers the blank metrics dashboard, snapshot scheduling, retention, running totals, and trends
- `references/insights.md` covers per-job memory and CPU, worker restart reasons, and supervisor samples
- `references/prometheus.md` covers the Prometheus scrape endpoint and the Grafana dashboard
- `references/schedule.md` covers the Schedule screen, Run Now, paused tasks, task metrics, and `Horizon::assertScheduleIsValid()`
- `references/mcp.md` covers the read-only MCP server and serving it over HTTP
- `references/redis-insight.md` covers payload sizes, Redis memory and eviction policy, and the Redis screen

## Basic Usage

### Installation

```bash
{{ $assist->artisanCommand('horizon:install') }}
```

### Supervisor Configuration

Define supervisors in `config/horizon.php`. The `environments` array merges into `defaults` and does not replace the whole supervisor block:

@boostsnippet("Supervisor Config", "php")
'defaults' => [
    'supervisor-1' => [
        'connection' => 'redis',
        'queue' => ['default'],
        'balance' => 'auto',
        'minProcesses' => 1,
        'maxProcesses' => 10,
        'tries' => 3,
    ],
],

'environments' => [
    'production' => [
        'supervisor-1' => ['maxProcesses' => 20, 'balanceCooldown' => 3],
    ],
    'local' => [
        'supervisor-1' => ['maxProcesses' => 2],
    ],
],
@endboostsnippet

### Dashboard Authorization

Restrict access in `App\Providers\HorizonServiceProvider`:

@boostsnippet("Dashboard Gate", "php")
protected function gate(): void
{
    Gate::define('viewHorizon', function (User $user) {
        return $user->is_admin;
    });
}
@endboostsnippet

### Inspecting a Running Horizon

When the `laravel/mcp` package is installed, Horizon registers a read-only MCP server named `horizon`. Prefer its tools (`queue-overview`, `list-supervisors`, `list-jobs`, `get-job`, `get-metrics`, `get-trends`, `list-batches`, `get-batch`, `get-redis-insight`) to inspect queues, workers and failed jobs before changing configuration. See `references/mcp.md`.

## Verification

1. Run `{{ $assist->artisanCommand('horizon') }}` and visit `/horizon`
2. Confirm dashboard access is restricted as expected
3. Check that metrics populate after scheduling `horizon:snapshot`

## Common Pitfalls

- Horizon only works with the Redis queue driver. Other drivers such as database and SQS are not supported.
- Redis Cluster is not supported. Horizon requires a standalone Redis connection.
- Always check `config/horizon.php` before making changes to understand the current supervisor and environment configuration.
- The `environments` array overrides only the keys you specify. It merges into `defaults` and does not replace it.
- The timeout chain must be ordered: job `timeout` less than supervisor `timeout` less than `retry_after`. The wrong order can cause jobs to be retried before Horizon finishes timing them out.
- The metrics dashboard stays blank until `horizon:snapshot` is scheduled. Running `{{ $assist->artisanCommand('horizon') }}` alone does not populate metrics.
- Workers read `insights.enabled` and the supervisor options when they boot. Run `{{ $assist->artisanCommand('horizon:terminate') }}` after changing them so the new processes pick them up.
- Always use `search-docs` for the latest Horizon documentation rather than relying on this skill alone.
