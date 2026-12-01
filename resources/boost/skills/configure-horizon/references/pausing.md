# Pausing & Resuming

## Where to Find It

Search with `search-docs`:
- `"horizon pausing"` for `horizon:pause` and `horizon:continue`
- `"pausing queues"` for the framework's `queue:pause` and `queue:resume` commands

Pausing single queues from the dashboard and the pause controls on the dashboard are specific to this Horizon build.

## What to Watch For

### There are four levels of pausing

- **Master supervisors:** `horizon:pause` and `horizon:continue` signal the masters on the current server only. The **Pause** / **Resume** buttons on the dashboard reach the masters on every server through Redis.
- **One supervisor:** `horizon:pause-supervisor {name}` and `horizon:continue-supervisor {name}` on the server that runs it.
- **One queue:** the **Pause** / **Resume** button on the queue's row of the dashboard, or the framework's `queue:pause redis:emails` and `queue:resume redis:emails`. Pausing a comma-joined pool pauses each of its queues.
- **All queues:** `queue:pause --all` and `queue:resume --all`. The dashboard shows a banner with a **Resume All** button, which keeps the queues that were paused on their own.

### Pausing single queues has framework and cache requirements

Pausing one queue needs Laravel 12.40 or later and a default cache store shared with the workers, so not `array` or `null`. Pausing all queues needs Laravel 13.25 or later. Without them, the dashboard hides the queue buttons and explains why.

### A paused queue keeps its jobs and its workers stop taking them

Jobs are still pushed to a paused queue and wait there. When balancing, the autoscaler treats a paused queue as empty, so its processes move to the queues that are still running.

### Paused work can go unnoticed

The `queue_paused` alert check fires when a master, a supervisor, a queue or all queues stay paused for 15 minutes (`for` is 900 seconds). See the horizon-alerts skill.
