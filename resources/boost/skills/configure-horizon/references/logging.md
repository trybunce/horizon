# Job Lifecycle Logging

## Where to Find It

The lifecycle log and the previous attempt failures are specific to this Horizon build. They are configured by the `log_channel` and `attempt_exceptions` options of `config/horizon.php`.

## What to Watch For

### Set `log_channel` to log every transition of every job

```php
// config/logging.php
'channels' => [
    'horizon' => [
        'driver' => 'daily',
        'path' => storage_path('logs/horizon.log'),
        'level' => env('HORIZON_LOG_LEVEL', 'info'),
    ],
],
```

Then set `HORIZON_LOG_CHANNEL=horizon`. Leave it empty to turn the logging off. A channel that is not defined in `config/logging.php` falls back to the default channel.

### Each event has a fixed level, so the channel's level sets the volume

- `debug`: `job.pending`, `job.reserved`, `job.completed`
- `info`: `job.released` (most reasons), `job.retried`, `job.migrated`, `job.interrupted`, `job.debounced`
- `warning`: `job.released` after an exception, `job.timed_out`, `job.reservation_expired`, `job.worker_lost`, `job.retry_until_before_available`, `job.rate_limited_dropped`, `job.throttled_exception_deleted`, `job.overlap_dropped`, `queue.failed_over`, `worker.supervisor_lost`, `master.already_running`
- `error`: `job.failed`

A channel at `info` logs everything but the happy path; at `warning` it logs only trouble. Every entry about a job carries `event`, `job_id`, `job`, `connection` and `queue`, and releases carry a `reason` such as `exception`, `rate_limited` or `without_overlapping`.

### `job.reservation_expired` means a job may run twice

It is logged when a job was still reserved when the connection's `retry_after` passed and Redis put it back on the queue. The usual cause is a job or supervisor `timeout` that is not below `retry_after`.

### `job.worker_lost` means a worker died while it ran a job

It carries the `pid` and `host` of the worker and the `attempt` that was lost. The job was put back on its queue. Look for the cause in the deploy log, the out of memory killer of the server, or a supervisor `timeout` shorter than the job, which kills the worker when it is scaled down.

### `worker.supervisor_lost` means a supervisor was killed or crashed

Each of its workers logs this line when it stops, after its last job. The line carries the `supervisor`, its `supervisor_pid`, and the `pid` and `host` of the worker. The master starts a new supervisor by itself, unless it was killed too. Look for the cause in the out of memory killer of the server or the PHP error log. A channel that writes to `stderr` does not get this line, because only the supervisor read the output of its workers.

### `master.already_running` means Horizon was started twice

It is logged at the start of the second one. `master` and `master_pid` name the one that already ran, `pid` is the new one. Stop one of them, as `references/supervisors.md` explains.

### `attempt_exceptions` keeps the failures of attempts that will be retried

When an attempt throws and the job will be retried, Horizon keeps its exception with the job and shows it on the job's page. The default keeps the last failure per job; use 0 to keep none.
