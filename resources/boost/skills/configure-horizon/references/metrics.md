# Metrics & Snapshots

## Where to Find It

Search with `search-docs`:
- `"horizon metrics snapshot"` for the snapshot command and scheduling
- `"horizon trim snapshots"` for retention configuration

Wait times, running totals, scheduled task metrics and trends are specific to this Horizon build and are configured in the `metrics` and `trends` options of `config/horizon.php`.

## What to Watch For

### Metrics dashboard stays blank until `horizon:snapshot` is scheduled

Running `horizon` artisan command does not populate metrics automatically. The metrics graph is built from snapshots, so `horizon:snapshot` must be scheduled to run every 5 minutes via Laravel's scheduler.

### Register the snapshot in the scheduler rather than running it manually

A single manual run populates the dashboard momentarily but will not keep it updated. Search `"horizon metrics snapshot"` for the exact scheduler registration syntax, which differs between Laravel 10 and 11+.

### `metrics.trim_snapshots` is a snapshot count, not a time duration

The `trim_snapshots.job`, `trim_snapshots.queue` and `trim_snapshots.task` values in `config/horizon.php` are counts of snapshots to keep, not minutes or hours. With the default of 24 snapshots at 5-minute intervals, that provides 2 hours of history. Increase the value to retain more history at the cost of Redis memory usage.

### Lower `snapshot_lock` when snapshots run more often than every 5 minutes

`horizon:snapshot` holds a lock for `snapshot_lock` seconds less 30 (300 by default) so only one server stores each snapshot. Scheduling it every minute with the default lock silently skips most snapshots; set `snapshot_lock` to the schedule's interval in seconds.

### Runtime and wait are moving averages, failures are counted

Each job moves the runtime and wait by `ema_alpha` (0.05) toward its own value. The wait of a job class is the time from when the job became available to when a worker reserved it; on the queues tab the same column shows the time to clear the queue. Processed, failed, timed out and released jobs are also kept as running totals per job, queue and scheduled task until `horizon:clear-metrics` runs, which the Prometheus export and several alert checks read.

### Trends need no scheduler

The backlog, the wait of the oldest job and the failures of each queue are sampled by the master supervisor once per `trends.interval` (15 minutes) and kept for `trends.retention` (24 hours). They are shown under the metrics. `horizon:clear-metrics` does not clear them.

### Scheduled tasks have their own metrics

Runs of scheduled commands, shell commands and closures with a description are measured as tasks; job tasks are measured as their job. Use the Jobs / Scheduled Tasks / Both switch on the Jobs tab of the metrics screen.
