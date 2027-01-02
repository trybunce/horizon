# Job Actions

## Where to Find It

These dashboard actions are specific to this Horizon build. The job list is at `/horizon/jobs/{status}` with tabs for In Progress, Pending, Scheduled, Retries, Completed and Failed, and each queue on the dashboard links to its own list.

## What to Watch For

### Only waiting jobs can be deleted or run now

- **Delete** removes a pending or delayed job from its queue (Pending, Scheduled and Retries tabs).
- **Perform Now** moves a delayed job onto its queue so it runs right away (Scheduled and Retries tabs).
- **Empty Queue** on a queue's job list deletes its ready and delayed jobs, never the jobs being processed. `horizon:clear {connection?} --queue=` does the same from the command line.

Deleting or emptying also releases the `ShouldBeUnique` locks of the removed jobs, so the same jobs can be dispatched again. Running jobs keep their locks.

### Failed jobs can be retried in bulk

The Failed tab has **Retry Selected** and **Retry All Visible**. Jobs that already have a completed retry are skipped.

### Stopping a running job kills its worker

**Stop** on the In Progress tab asks the master supervisor on the job's server to kill the worker running it. The master then puts the reserved job back on its queue within a minute, where Horizon fails it at once with "The job was stopped from the dashboard." With `release_lost_jobs` off, this waits for the connection's `retry_after`. Horizon remembers stopped jobs for `cancel_expires` minutes (60 by default), so keep that value above `retry_after` and the longest job timeout, or the job may run again.

### Jobs of dead workers come back within a minute

A worker that is killed (deploy, out of memory, `kill -9`) leaves its job reserved. The master supervisor on the same server sees that the process is gone and puts the job back on its queue. The lost run counts as an attempt, so a job with no tries left fails. This is on by default (`release_lost_jobs`, `HORIZON_RELEASE_LOST_JOBS`).

- A job without a limit on its tries (no `tries` on the job or its supervisor, or a job with `retryUntil`) fails with a `WorkerLostException` once 3 workers died while they ran it. Find out what kills the worker before you retry it.
- Runs that timed out do not count toward those 3, unless `attempt_exceptions` is 0. Limit them with `maxExceptions` or `failOnTimeout` on the job.
- Turn it off when several servers or containers share one host name. A master only sees the processes of its own one, so a job that still runs on another one would run twice.
- Nothing is put back while two Horizons with the same host name run, because one may not see the processes of the other. Stop one of them.
- Use Horizon's `WithoutOverlapping` middleware with `lock_insights` on, so the overlap lock of the lost run is released too. Any other overlap lock stays until it expires, which delays the job, or drops it when it uses `dontRelease()`.
- Jobs of a server that is gone for good, or whose host name changed, wait for the connection's `retry_after`. So do jobs whose worker's process ID another process now uses, which can happen after a restart. Keep it short but above the longest job, and put long jobs on their own connection.

### Every action requires the viewHorizon gate

The actions use the same authorization as the dashboard. Anyone who can see Horizon can delete, run, retry and stop jobs.
