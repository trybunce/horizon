# Schedule Screen

## Where to Find It

The Schedule screen (`/horizon/schedule`) is specific to this Horizon build and is configured in the `schedule` option of `config/horizon.php`. Search with `search-docs` for `"task scheduling"` for the scheduler itself.

## What to Watch For

### Runs are recorded from the scheduler, which must keep running

Horizon records every run of every scheduled task from `schedule:run` or `schedule:work`: whether it ran, failed, was skipped, is still running, or was missed because no scheduler ran it. When no scheduler has started a tick for a while, the screen says so; check that `schedule:run` runs every minute or that `schedule:work` is running. Turn the screen and the recording off with `HORIZON_SCHEDULE=false`.

### Paused tasks skip themselves on every server

**Pause** on a task makes every scheduler skip it until it is resumed, at the cost of one Redis read per due task. A paused task is never reported as missed. If Redis cannot be reached, the task runs.

### Run Now goes through the queue

**Run Now** queues a job on `schedule.connection` and `schedule.queue` (the application defaults when empty), so a Horizon worker must serve that queue. The worker starts the task in the background and finds it by its command or description, cron expression and timezone, so it needs the same release of the code as the scheduler. It respects `withoutOverlapping()`. It is refused on the `sync`, `deferred` and `null` queue connections.

### Identical tasks cannot be told apart

Tasks are identified by their command or description, expression and timezone. Give closures and duplicated commands a `->description()` so they get their own row and their own metrics.

### Assert the schedule is valid in a test

```php
use Laravel\Horizon\Horizon;

public function test_the_schedule_is_valid(): void
{
    Horizon::assertScheduleIsValid();
}
```

It reports invalid cron expressions and timezones, unknown Artisan commands, job classes and callbacks, and tasks that cannot be told apart. Under PHPUnit it fails the test; elsewhere it throws `Laravel\Horizon\Exceptions\InvalidSchedule`.

### Task metrics

Task runs are measured like jobs and kept for `metrics.trim_snapshots.task` snapshots. See `references/metrics.md`.
