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

**Stop** on the In Progress tab asks the master supervisor on the job's server to kill the worker running it. Redis later puts the reserved job back on its queue, where Horizon fails it at once with "The job was stopped from the dashboard." Horizon remembers stopped jobs for `cancel_expires` minutes (60 by default), so keep that value above the connection's `retry_after` and the longest job timeout, or the job may run again.

### Every action requires the viewHorizon gate

The actions use the same authorization as the dashboard. Anyone who can see Horizon can delete, run, retry and stop jobs.
