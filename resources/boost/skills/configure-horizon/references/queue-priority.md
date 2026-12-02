# Weighted Queues & Front-of-Queue Dispatch

## Where to Find It

These options are specific to this Horizon build and are not in the official documentation. The source of truth is `Laravel\Horizon\SupervisorOptions::$queueWeights`, `Laravel\Horizon\WeightedQueueOrder` and the `Laravel\Horizon\InteractsWithFrontOfQueue` trait.

## What to Watch For

### Without weights, a worker always drains its queues from left to right

A supervisor with `'queue' => ['high', 'default']` and `'balance' => false` checks `high` first on every poll, so a busy `high` queue can starve `default`. Weights change that to a weighted draw.

### `queueWeights` gives each queue a share of the polls instead of a strict order

```php
'supervisor-1' => [
    'connection' => 'redis',
    'queue' => ['high', 'default'],
    'balance' => false,
    'queueWeights' => ['high' => 3, 'default' => 1],
],
```

On each poll the worker draws the order of its queues at random, in proportion to the weights. With the weights above, `high` comes first about three polls out of four, and `default` is still served while `high` is busy. Queues without a weight, or with a weight below 1, count as 1.

### `queueWeights` only applies when `balance` is false

When balancing (`auto` or `simple`), each queue already gets its own pool of workers, so Horizon refuses to start with "The [supervisor-1.queueWeights] option only applies when [balance] is false". Use weights to share one pool of workers between queues, and balancing to give each queue its own workers. For a hard priority, the separate supervisors pattern in `references/supervisors.md` still applies.

### A worker waits on all of its queues at once

While its queues are empty, a worker blocks on every queue it serves rather than on the first one only, so a job pushed to any of them is picked up right away.

### Dispatch urgent jobs to the front of their queue with `onFront()`

Add the `Laravel\Horizon\InteractsWithFrontOfQueue` trait to the job, then call `onFront()` when dispatching:

```php
use Laravel\Horizon\InteractsWithFrontOfQueue;

class SendPasswordReset implements ShouldQueue
{
    use Dispatchable, InteractsWithFrontOfQueue, Queueable;
}

SendPasswordReset::dispatch($user)->onFront();
```

The job is pushed onto the head of its queue, so it is the next job a worker takes from that queue. It does not jump ahead of other queues, and a delayed job ignores `onFront()` and joins the back of the queue once it is due.
