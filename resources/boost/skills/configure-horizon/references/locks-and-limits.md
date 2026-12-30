# Locks & Limits

## Where to Find It

The Locks & Limits screen (`/horizon/locks`), the drop-in job middleware and the stranded lock handling are specific to this Horizon build. Search with `search-docs` for `"queue job middleware"` and `"unique jobs"` for the framework features they build on.

## What to Watch For

### Use Horizon's drop-in middleware to see what limiters hold back and drop

`Laravel\Horizon\Middleware\RateLimited`, `RateLimitedWithRedis`, `ThrottlesExceptions`, `ThrottlesExceptionsWithRedis` and `WithoutOverlapping` extend the framework classes of the same name, with the same constructors and fluent methods. Swap the import and nothing else changes:

```php
use Laravel\Horizon\Middleware\RateLimited;
use Laravel\Horizon\Middleware\WithoutOverlapping;

public function middleware(): array
{
    return [
        new RateLimited('uploads'),
        (new WithoutOverlapping($this->user->id))->releaseAfter(60),
    ];
}
```

They count the jobs each limiter released and dropped and the exceptions it throttled for the Locks & Limits screen, record why a job was released (`rate_limited`, `throttled_exception`, `exceptions_throttled`, `without_overlapping`), and log dropped jobs. The framework's own middleware keep working but are invisible to Horizon.

### The screen shows held locks, skipped dispatches and limits

It lists the unique and overlap locks held by jobs, flagging the stranded ones, the dispatches skipped because a unique lock was held, debounced jobs, and per limiter the jobs held back and dropped over the last 24 hours. Locks can be released from the screen, one at a time or several selected ones together. Tracking is on by default; set `HORIZON_LOCK_INSIGHTS=false` to store nothing. Lock keys and unique IDs are never logged, only a hash.

### Skipped dispatches need Laravel 13.25 or a trait

Before Laravel 13.25, the framework does not report a dispatch it skipped. Add the `Laravel\Horizon\Locks\TracksSkippedDispatches` trait to the unique job to track it. The trait defines `uniqueVia()`, so it cannot be used on a job that already defines that method.

### Unique locks can be stranded by early failures

A `ShouldBeUniqueUntilProcessing` job that fails before it runs, such as one picked up after its `retryUntil`, keeps its lock and blocks new dispatches. Horizon releases such a lock when the job still owns it (`release_stranded_unique_locks`, on by default). Release the locks left behind by finished or missing jobs with:

```bash
php artisan horizon:release-stranded-locks --dry-run
php artisan horizon:release-stranded-locks
```

Overlap locks younger than the connection's `retry_after` are left alone, as their job may still be running.

### Related alerts

The `stranded_lock` and `limiter_drop` alert checks need lock insights. See the horizon-alerts skill.
