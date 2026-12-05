# Alert Checks

## Where to Find It

The checks are configured under `alerts.checks` in `config/horizon.php`, keyed by their slug. Every check accepts `enabled`, `for` (seconds the condition must hold before it is sent), `threshold`, `window` (seconds looked back), `severity` (`critical`, `warning` or `info`) and `cooldown` (seconds between reminders, the global `alerts.cooldown` by default). The **Checks** tab of the Alerts screen and `horizon:alerts` show the settings each check really uses.

## Queues

| Check | Fires when | Options (defaults) | Severity |
|---|---|---|---|
| `queue_wait` | the oldest job of a queue waited longer than the threshold; paused queues are skipped | `for` 60, `threshold` 60, `queues` | warning |
| `queue_stalled` | a pool has waiting jobs and workers but finished no job in `window` | `for` 300, `window` 60 | critical |
| `queue_not_draining` | over `window`, the backlog grew, the time to clear went up and is at or above `threshold` | `for` 300, `threshold` 900, `window` 600, `queues` | warning |
| `queue_paused` | a master, a supervisor, a queue or all queues stayed paused | `for` 900 | warning |
| `unserved_queue` | jobs pushed in the last day wait on a queue no supervisor of this environment serves; suggests a near-miss name | `for` 300, `ignore` (patterns, `connection:queue` when they contain a colon) | critical |

## Jobs

| Check | Fires when | Options (defaults) | Severity |
|---|---|---|---|
| `failure_rate` | failed jobs in `window` reach `threshold` | `threshold` 10, `window` 300, `per` `queue` or `job`, `mode` `count` or `percent`, `min_jobs` 20 (percent mode), `queues`, `jobs` (by class, with `per` `job`) | critical |
| `job_timeout` | timed out runs of a job class in `window` reach `threshold` | `threshold` 5, `window` 600, `jobs` (by class) | warning |
| `reservation_expired` | jobs were still reserved when `retry_after` passed, so they went back on the queue and may run twice; names the likely cause | `threshold` 1, `window` 900 | critical |

## Processes

| Check | Fires when | Options (defaults) | Severity |
|---|---|---|---|
| `horizon_down` | no master supervisor reports in; runs only from `horizon:check` | `for` 120 | critical |
| `supervisor_out_of_memory` | supervisors restarted for memory in `window` reach `threshold` | `threshold` 1, `window` 600 | warning |
| `master_out_of_memory` | masters restarted for memory in `window` reach `threshold` | `threshold` 1, `window` 600 | critical |
| `process_launch_failed` | worker processes failed to launch in `window` | `threshold` 1, `window` 600 | critical |
| `worker_crash_loop` | workers that exited without a reason in `window` reach `threshold`; needs insights | `threshold` 5, `window` 300 | critical |
| `memory_restarts` | workers restarted for memory in `window` reach `threshold`, naming the jobs that grow memory the most; needs insights | `threshold` 10, `window` 900 | warning |
| `misconfiguration` | a supervisor's `timeout` is not below its connection's `retry_after` | `cooldown` 86400 | warning |

## Locks

| Check | Fires when | Options (defaults) | Severity |
|---|---|---|---|
| `stranded_lock` | a unique or overlap lock is still held `threshold` seconds after its job ended; needs lock insights | `threshold` 300 | critical |
| `limiter_drop` | a rate limiter, exception throttle or overlap guard dropped `threshold` jobs in `window`; needs lock insights and Horizon's drop-in middleware | `threshold` 10, `window` 3600, `groups`, `circuit_open` 0 | warning |

`limiter_drop` `groups` are keyed by limiter name, by kind and name such as `rate_limiter:uploads`, or by job class. `circuit_open` above 0 raises a separate alert when an open exception throttle held back that many jobs.

## Redis and Payloads

| Check | Fires when | Options (defaults) | Severity |
|---|---|---|---|
| `redis_memory_high` | a Redis server uses `threshold` percent of its `maxmemory` or more; skipped without a limit; needs Redis insight | `for` 300, `threshold` 85 | warning |
| `redis_eviction_policy` | a Redis server's eviction policy may evict Horizon's data, at once; needs Redis insight | `cooldown` 86400 | critical for `allkeys-*`, warning for `volatile-*` |
| `large_payloads` | `threshold` payloads over `payloads.warn_bytes` were pushed in `window`; needs payload sizes | `threshold` 10, `window` 3600 | warning |

## What to Watch For

### Overrides are resolved per queue, then per pool

For the `queues` overrides, an entry for the queue beats one for its pool, otherwise the lowest threshold wins. `queue_wait` falls back to `waits` by pool key before its own `threshold`. An integer `0` turns the queue off; the string `"0"` is a threshold of 0.

### A check that cannot run says why

A check whose prerequisite is missing, such as insights for `worker_crash_loop`, is listed as not running with the reason on the Checks tab instead of failing silently. Turn a check off with `'enabled' => false`.

### Each subject alerts on its own

Alerts are keyed by check and subject, such as `queue_wait:redis:emails`, so each queue, supervisor or job class fires, reminds and recovers separately.
