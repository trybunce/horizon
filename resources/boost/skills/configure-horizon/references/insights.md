# Insights

## Where to Find It

Insights are specific to this Horizon build and are configured in the `insights` option of `config/horizon.php`. They are off by default.

## What to Watch For

### Enable insights, then restart the workers

```php
'insights' => [
    'enabled' => env('HORIZON_INSIGHTS', false),
    'skip_first_job' => true,
],
```

Workers and supervisors read the flag when they boot, so run `horizon:terminate` after setting `HORIZON_INSIGHTS=true`.

### What insights measure

- **Per job class and queue:** the worker's peak memory while running the job, how much its memory grew, and its CPU time. The metrics screen adds Peak Memory, CPU and Heap Growth columns.
- **Worker restarts by reason:** `memory`, `timed_out`, `max_jobs`, `max_time` and `crashed`, per supervisor and queue, with the memory and jobs processed at exit on recent Laravel versions. Scaling down and terminating are not counted as restarts.
- **Supervisor samples:** every 10 seconds, each supervisor samples the memory and CPU of its workers and its own memory; masters sample their own memory. These follow the `trends` interval and retention.

### `skip_first_job` keeps warm-up out of the memory figures

A worker's first job loads classes and fills caches, so its memory growth is not typical of the job. Leave `skip_first_job` on unless a supervisor only ever runs one job per worker.

### Alerts and Prometheus rely on insights

The `worker_crash_loop` and `memory_restarts` alert checks, and the memory, CPU and `worker_restarts_total` Prometheus metrics, stay empty while insights are off.
