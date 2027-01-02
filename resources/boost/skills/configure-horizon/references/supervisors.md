# Supervisor & Balancing Configuration

## Where to Find It

Search with `search-docs` before writing any supervisor config, as option names and defaults change between Horizon versions:
- `"horizon supervisor configuration"` for the full options list
- `"horizon balancing strategies"` for auto, simple, and false modes
- `"horizon autoscaling workers"` for autoScalingStrategy details
- `"horizon environment configuration"` for the defaults and environments merge

## What to Watch For

### The `environments` array merges into `defaults` rather than replacing it

The `defaults` array defines the complete base supervisor config. The `environments` array patches it per environment, overriding only the keys listed. There is no need to repeat every key in each environment block. A common pattern is to define `connection`, `queue`, `balance`, `autoScalingStrategy`, `tries`, and `timeout` in `defaults`, then override only `maxProcesses`, `balanceMaxShift`, and `balanceCooldown` in `production`.

### Use separate named supervisors to enforce queue priority

Horizon does not enforce queue order when using `balance: auto` on a single supervisor. The `queue` array order is ignored for load balancing. To process `notifications` before `default`, use two separately named supervisors: one for the high-priority queue with a higher `maxProcesses`, and one for the low-priority queue with a lower cap. The docs include an explicit note about this.

### Use `balance: false` to keep a fixed number of workers on a dedicated queue

Auto-balancing suits variable load, but if a queue should always have exactly N workers such as a video-processing queue limited to 2, set `balance: false` and `maxProcesses: 2`. Auto-balancing would scale it up during bursts, which may be undesirable.

### Keep the supervisor `timeout` above the longest job

A worker that is scaled down gets the supervisor's `timeout` in seconds to finish its job, then it is killed. A `timeout` of 0 means no time limit, so the worker finishes its job first. Prefer a real limit: with 0, a job that hangs blocks its worker until someone stops it, and a deploy does not wait for running jobs, because `horizon:terminate` waits no longer than the longest supervisor `timeout`.

### Run each application's Horizon only once per machine

`php artisan horizon` warns at start if another one with the same host name already runs on the machine, but it starts all the same. Both start all workers, so there are twice as many as configured, and the jobs of dead workers are not put back on their queues while both run. Stop one of them with `kill PID`, which lets its running jobs finish. If a process manager runs one of them, stop the other one, because the first would come back. `horizon:terminate` stops both.

### Workers stop on their own once their supervisor is gone

When a supervisor is killed (`kill -9`, out of memory), the master starts a new one with new workers. Each old worker ends its job first and then stops. A job that logs to `stderr` fails then, because only the supervisor read that output. An idle worker stops after `sleep` seconds at the latest, plus the `block_for` of its connection. It still runs a job that comes during this `block_for`, and with `block_for` 0 it waits for one.

The new supervisor counts the old workers that are still there, so it starts with fewer workers. It adds the others as fast as `balanceMaxShift` and `balanceCooldown` allow, which takes a while for a supervisor with many workers and long jobs.

### Set `balanceCooldown` to prevent rapid worker scaling under bursty load

When using `balance: auto`, the supervisor can scale up and down rapidly under bursty load. Set `balanceCooldown` to the number of seconds between scaling decisions, typically 3 to 5, to smooth this out. `balanceMaxShift` limits how many processes are added or removed per cycle.
