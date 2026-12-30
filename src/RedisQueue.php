<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Queue\RedisQueue as BaseQueue;
use Illuminate\Redis\Connections\PhpRedisClusterConnection;
use Illuminate\Redis\Connections\PredisClusterConnection;
use Illuminate\Support\Str;
use Laravel\Horizon\Events\JobDeleted;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobPushed;
use Laravel\Horizon\Events\JobReleased;
use Laravel\Horizon\Events\JobReserved;
use Laravel\Horizon\Events\JobsMigrated;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\LockStats;
use Laravel\Horizon\Locks\UniqueLockDetails;

class RedisQueue extends BaseQueue
{
    /**
     * The job that last pushed to queue via the "push" method.
     *
     * @var object|string
     */
    protected $lastPushed;

    /**
     * The arguments of the job that is about to be pushed via the "push" method.
     *
     * @var array|null
     */
    protected $lastPushedArguments;

    /**
     * Indicates if jobs are being popped without blocking while the queues are scanned.
     *
     * @var bool
     */
    protected $scanning = false;

    /**
     * The Redis keys of the queues checked by the last scan.
     *
     * @var array<int, string>
     */
    protected $scannedQueues = [];

    /**
     * Get the number of queue jobs that are ready to process.
     *
     * @param  string|null  $queue
     * @return int
     */
    public function readyNow($queue = null)
    {
        $key = method_exists(parent::class, 'getQueueRedisKey')
            ? $this->getQueueRedisKey($queue)
            : $this->getQueue($queue);

        return $this->getConnection()->llen($key);
    }

    /**
     * Get the payload of the oldest job that is ready to process.
     *
     * @param  string|null  $queue
     * @return string|null
     */
    public function oldestReadyJob($queue = null)
    {
        $key = method_exists(parent::class, 'getQueueRedisKey')
            ? $this->getQueueRedisKey($queue)
            : $this->getQueue($queue);

        return $this->getConnection()->lindex($key, 0) ?: null;
    }

    /**
     * Get the number of delayed jobs waiting to become available on the queue.
     *
     * @param  string|null  $queue
     * @return int
     */
    public function delayedCount($queue = null)
    {
        $key = method_exists(parent::class, 'getQueueRedisKey')
            ? $this->getQueueRedisKey($queue)
            : $this->getQueue($queue);

        return $this->getConnection()->zcard($key.':delayed');
    }

    /**
     * Get a range of the job payloads that are ready to process, in the order they will be processed.
     *
     * @param  string|null  $queue
     * @param  int  $start
     * @param  int  $stop
     * @return array
     */
    public function readyPayloads($queue, $start, $stop)
    {
        $key = method_exists(parent::class, 'getQueueRedisKey')
            ? $this->getQueueRedisKey($queue)
            : $this->getQueue($queue);

        return $this->getConnection()->lrange($key, $start, $stop) ?: [];
    }

    /**
     * Get a range of the job payloads that are delayed, soonest available first.
     *
     * @param  string|null  $queue
     * @param  int  $start
     * @param  int  $stop
     * @return array
     */
    public function delayedPayloads($queue, $start, $stop)
    {
        return $this->getConnection()->zrange($this->queueKey($queue).':delayed', $start, $stop) ?: [];
    }

    /**
     * Get the number of seconds a reserved job may run before it is put back on its queue.
     *
     * @return int|null
     */
    public function retryAfter()
    {
        return $this->retryAfter;
    }

    /**
     * Determine which of the given jobs are still in the reserved set of their queue.
     *
     * Each job is given as its queue, its exact reserved payload and its ID. A job is looked up by its
     * payload, or by its ID when its payload is not known. The results keep the order of the jobs.
     *
     * @param  array<int, array{0: string|null, 1: string|null, 2: string|null}>  $jobs
     * @return array<int, bool>
     */
    public function holdsReserved(array $jobs)
    {
        $jobs = array_values($jobs);

        $lookups = array_filter($jobs, fn ($job) => is_string($job[1]) && $job[1] !== '');

        $scores = $this->reservedScores($lookups);

        $held = [];

        foreach ($jobs as $index => [$queue, $payload, $id]) {
            $held[$index] = array_key_exists($index, $lookups)
                ? is_numeric($scores[$index] ?? null)
                : $this->holdsReservedId($queue, (string) $id);
        }

        return $held;
    }

    /**
     * Get the score of each of the given reserved payloads in the reserved set of its queue, keeping their keys.
     *
     * @param  array<int, array{0: string|null, 1: string}>  $jobs
     * @return array<int, mixed>
     */
    protected function reservedScores(array $jobs)
    {
        if (empty($jobs)) {
            return [];
        }

        // Redis Cluster does not pipeline commands for keys in different hash slots...
        if ($this->usesRedisCluster()) {
            return array_map(fn ($job) => $this->getConnection()->zscore($this->queueKey($job[0]).':reserved', $job[1]), $jobs);
        }

        $scores = $this->getConnection()->pipeline(function ($pipe) use ($jobs) {
            foreach ($jobs as [$queue, $payload]) {
                $pipe->zscore($this->queueKey($queue).':reserved', $payload);
            }
        });

        return array_combine(array_keys($jobs), array_pad(array_values((array) $scores), count($jobs), null));
    }

    /**
     * Determine if a job with the given ID is in the reserved set of the given queue.
     *
     * @param  string|null  $queue
     * @param  string  $id
     * @return bool
     */
    protected function holdsReservedId($queue, $id)
    {
        if ($id === '') {
            return false;
        }

        $key = $this->queueKey($queue).':reserved';

        for ($start = 0; ! empty($payloads = $this->getConnection()->zrange($key, $start, $start + 99)); $start += 100) {
            foreach ($payloads as $payload) {
                $decoded = json_decode($payload, true);

                if (($decoded['uuid'] ?? $decoded['id'] ?? null) === $id) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Remove the given job payload from the queue if it is still pending or delayed.
     *
     * @param  string|null  $queue
     * @param  string  $payload
     * @return bool
     */
    public function deleteWaiting($queue, $payload)
    {
        $key = $this->queueKey($queue);

        return (bool) $this->getConnection()->eval(
            LuaScripts::deleteWaiting(), 3, $key, $key.':delayed', $key.':notify', $payload
        );
    }

    /**
     * Move the given delayed job payload onto the queue so it is processed right away.
     *
     * @param  string|null  $queue
     * @param  string  $payload
     * @return bool
     */
    public function performNow($queue, $payload)
    {
        $key = $this->queueKey($queue);

        return (bool) $this->getConnection()->eval(
            LuaScripts::performNow(), 3, $key.':delayed', $key, $key.':notify', $payload
        );
    }

    /**
     * Move the given reserved job payload back onto the queue right away, if it is still reserved.
     *
     * The payload of every attempt is different, so a job another worker picked up meanwhile stays with it.
     *
     * @param  string|null  $queue
     * @param  string  $payload
     * @return bool
     */
    public function releaseReserved($queue, $payload)
    {
        $key = $this->queueKey($queue);

        return (bool) $this->getConnection()->eval(
            LuaScripts::performNow(), 3, $key.':reserved', $key, $key.':notify', $payload
        );
    }

    /**
     * Change the time the given delayed job payload becomes available, if it is still delayed.
     *
     * @param  string|null  $queue
     * @param  string  $payload
     * @param  int  $availableAt
     * @return bool
     */
    public function reschedule($queue, $payload, $availableAt)
    {
        return (bool) $this->getConnection()->eval(
            LuaScripts::reschedule(), 1, $this->queueKey($queue).':delayed', (int) $availableAt, $payload
        );
    }

    /**
     * Move jobs that are ready to process from one queue onto the back of another, keeping their order.
     *
     * Given a number, up to that many jobs are moved from the front of the queue. Given raw payloads,
     * one occurrence of each payload that is still on the queue is moved, in the given order. The
     * target queue may be on another queue connection.
     *
     * @param  string|null  $from
     * @param  string|null  $to
     * @param  int|array<int, string>  $jobs
     * @param  \Laravel\Horizon\RedisQueue|null  $target
     * @return array<int, string>  The raw payloads of the moved jobs
     */
    public function moveReady($from, $to, $jobs, ?RedisQueue $target = null)
    {
        [$limit, $payloads] = $this->moveSelection($jobs);

        $target ??= $this;

        if ($limit < 1 || $this->isSameQueue($from, $to, $target)) {
            return [];
        }

        if (! $this->movesAtomicallyTo($target)) {
            return $this->copyReady($from, $to, $payloads ?: $this->readyPayloads($from, 0, $limit - 1), $target);
        }

        $source = $this->queueKey($from);
        $destination = $target->queueKey($to);

        return $this->getConnection()->eval(
            LuaScripts::moveReady(), 4, $source, $source.':notify', $destination, $destination.':notify', $limit, ...$payloads
        ) ?: [];
    }

    /**
     * Copy each of the given ready payloads onto the back of the target queue, then remove it from the source queue.
     *
     * The copy is pushed first, so a crash in between runs the job twice instead of losing it. When the
     * job left the source queue meanwhile, for example because a worker reserved it, the copy is removed.
     *
     * @param  string|null  $from
     * @param  string|null  $to
     * @param  array<int, string>  $payloads
     * @param  \Laravel\Horizon\RedisQueue  $target
     * @return array<int, string>
     */
    protected function copyReady($from, $to, array $payloads, RedisQueue $target)
    {
        $source = $this->queueKey($from);
        $destination = $target->queueKey($to);

        $moved = [];

        foreach ($payloads as $payload) {
            $target->getConnection()->rpush($destination, $payload);
            $target->getConnection()->rpush($destination.':notify', 1);

            if ($this->getConnection()->lrem($source, 1, $payload) > 0) {
                $this->getConnection()->lpop($source.':notify');

                $moved[] = $payload;
            } elseif ($target->getConnection()->lrem($destination, -1, $payload) > 0) {
                $target->getConnection()->lpop($destination.':notify');
            }
        }

        return $moved;
    }

    /**
     * Move delayed jobs from one queue to another, keeping the time they become available.
     *
     * Given a number, up to that many jobs are moved, soonest available first. Given raw payloads,
     * each payload that is still delayed on the queue is moved, in the given order. The target
     * queue may be on another queue connection.
     *
     * @param  string|null  $from
     * @param  string|null  $to
     * @param  int|array<int, string>  $jobs
     * @param  \Laravel\Horizon\RedisQueue|null  $target
     * @return array<int, string>  The raw payloads of the moved jobs
     */
    public function moveDelayed($from, $to, $jobs, ?RedisQueue $target = null)
    {
        [$limit, $payloads] = $this->moveSelection($jobs);

        $target ??= $this;

        if ($limit < 1 || $this->isSameQueue($from, $to, $target)) {
            return [];
        }

        if (! $this->movesAtomicallyTo($target)) {
            return $this->copyDelayed($from, $to, $payloads, $limit, $target);
        }

        return $this->getConnection()->eval(
            LuaScripts::moveDelayed(), 2, $this->queueKey($from).':delayed', $target->queueKey($to).':delayed', $limit, ...$payloads
        ) ?: [];
    }

    /**
     * Copy delayed jobs onto the target queue with the same run time, then remove each from the source queue.
     *
     * Like ready jobs, a copy that is no longer needed because the job left the source queue meanwhile
     * is removed. A job the target already holds stays where it is, since the two connections may
     * share their keys, in which case removing it from the source would remove the only copy.
     *
     * @param  string|null  $from
     * @param  string|null  $to
     * @param  array<int, string>  $payloads
     * @param  int  $limit
     * @param  \Laravel\Horizon\RedisQueue  $target
     * @return array<int, string>
     */
    protected function copyDelayed($from, $to, array $payloads, $limit, RedisQueue $target)
    {
        $source = $this->queueKey($from).':delayed';
        $destination = $target->queueKey($to).':delayed';

        $scores = empty($payloads)
            ? ($this->getConnection()->zrange($source, 0, $limit - 1, ['withscores' => true]) ?: [])
            : array_combine($payloads, array_map(fn ($payload) => $this->getConnection()->zscore($source, $payload), $payloads));

        $moved = [];

        foreach ($scores as $payload => $score) {
            if (! is_numeric($score)) {
                continue;
            }

            $payload = (string) $payload;

            if ($target->getConnection()->zadd($destination, $score, $payload) < 1) {
                continue;
            }

            if ($this->getConnection()->zrem($source, $payload) > 0) {
                $moved[] = $payload;
            } else {
                $target->getConnection()->zrem($destination, $payload);
            }
        }

        return $moved;
    }

    /**
     * Determine if the given queues are the same queue, which jobs must never be moved onto.
     *
     * Moving a delayed job onto its own queue would add it and then remove it again.
     *
     * @param  string|null  $from
     * @param  string|null  $to
     * @param  \Laravel\Horizon\RedisQueue  $target
     * @return bool
     */
    protected function isSameQueue($from, $to, RedisQueue $target)
    {
        return $target->getConnection() === $this->getConnection() && $this->queueKey($from) === $target->queueKey($to);
    }

    /**
     * Determine if jobs can be moved onto the given queue connection by a single script.
     *
     * A script only reaches the keys of one server, and the keys of two queues may live on
     * different nodes of a Redis Cluster.
     *
     * @param  \Laravel\Horizon\RedisQueue  $target
     * @return bool
     */
    protected function movesAtomicallyTo(RedisQueue $target)
    {
        return $target->getConnection() === $this->getConnection() && ! $this->usesRedisCluster();
    }

    /**
     * Get the maximum number of jobs to move and the exact payloads to move, if any.
     *
     * @param  int|array<int, string>  $jobs
     * @return array{0: int, 1: array<int, string>}
     */
    protected function moveSelection($jobs)
    {
        return is_array($jobs)
            ? [count($jobs), array_values($jobs)]
            : [max(0, (int) $jobs), []];
    }

    /**
     * Get the Redis key of the list of the given queue's ready jobs, without the connection's prefix.
     *
     * @param  string|null  $queue
     * @return string
     */
    public function redisKey($queue = null)
    {
        return $this->queueKey($queue);
    }

    /**
     * Get the Redis key of the given queue.
     *
     * @param  string|null  $queue
     * @return string
     */
    protected function queueKey($queue)
    {
        return method_exists(parent::class, 'getQueueRedisKey')
            ? $this->getQueueRedisKey($queue)
            : $this->getQueue($queue);
    }

    /**
     * Push a new job onto the queue.
     *
     * @param  object|string  $job
     * @param  mixed  $data
     * @param  string|null  $queue
     * @return mixed
     */
    #[\Override]
    public function push($job, $data = '', $queue = null)
    {
        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $this->getQueue($queue), $data),
            $queue,
            null,
            function ($payload, $queue) use ($job) {
                $this->lastPushed = $job;
                $this->lastPushedArguments = JobArguments::for($job);

                return $this->shouldPushToFront($job)
                    ? $this->pushRawOnFront($payload, $queue)
                    : $this->pushRaw($payload, $queue);
            }
        );
    }

    /**
     * Push a raw payload onto the queue.
     *
     * @param  string  $payload
     * @param  string|null  $queue
     * @param  array  $options
     * @return mixed
     */
    #[\Override]
    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $payload = (new JobPayload($payload))->prepare($this->lastPushed);

        $arguments = $this->lastPushedArguments;

        $this->lastPushedArguments = null;

        $this->event($this->getQueue($queue), new JobPending($payload->value, null, $arguments));

        parent::pushRaw($payload->value, $queue, $options);

        $this->event($this->getQueue($queue), new JobPushed($payload->value));

        return $payload->id();
    }

    /**
     * Push a raw payload onto the front of the queue.
     *
     * @param  string  $payload
     * @param  string|null  $queue
     * @return mixed
     */
    public function pushRawOnFront($payload, $queue = null)
    {
        $payload = (new JobPayload($payload))->prepare($this->lastPushed);

        $arguments = $this->lastPushedArguments;

        $this->lastPushedArguments = null;

        $this->event($this->getQueue($queue), new JobPending($payload->value, null, $arguments));

        $key = method_exists(parent::class, 'getQueueRedisKey')
            ? $this->getQueueRedisKey($queue)
            : $this->getQueue($queue);

        $this->getConnection()->eval(
            LuaScripts::pushToFront(), 2, $key, $key.':notify', $payload->value
        );

        $this->event($this->getQueue($queue), new JobPushed($payload->value));

        return $payload->id();
    }

    /**
     * Determine if the given job should be pushed onto the front of the queue.
     *
     * @param  object|string  $job
     * @return bool
     */
    protected function shouldPushToFront($job)
    {
        return is_object($job) && ($job->pushToFront ?? false) === true;
    }

    /**
     * Create a payload string from the given job and data.
     *
     * @param  string  $job
     * @param  string  $queue
     * @param  mixed  $data
     * @return array
     */
    #[\Override]
    protected function createPayloadArray($job, $queue, $data = '')
    {
        $payload = parent::createPayloadArray($job, $queue, $data);

        $payload['id'] = $payload['uuid'];

        return is_object($job) && isset($this->container)
            ? $this->recordLocks($job, $payload, $queue)
            : $payload;
    }

    /**
     * Record the unique lock and debounce the given job took while being dispatched.
     *
     * @param  object  $job
     * @param  array  $payload
     * @param  string|null  $queue
     * @return array
     */
    protected function recordLocks($job, array $payload, $queue)
    {
        $details = $this->container->make(UniqueLockDetails::class);

        if ($lock = $details->forDispatch($job)) {
            if (! is_null($record = $details->seal($lock))) {
                $payload['uniqueLock'] = $record;
            }

            // Until the job is seen on the queue, the lock is not linked to it...
            $this->container->make(LockIndex::class)->putUnique(
                $lock, $payload['uuid'], $payload['displayName'] ?? null, $this->getConnectionName(),
                Str::replaceFirst('queues:', '', $queue ?: $this->default), false
            );
        }

        if (! empty($job->debounceOwner ?? '')) {
            $stats = $this->container->make(LockStats::class);

            $stats->recordDebounce($payload['displayName'] ?? get_class($job), 'queued');

            // A debounced job is only queued without a delay when its maximum wait ran out...
            if (($job->delay ?? null) === 0) {
                $stats->recordDebounce($payload['displayName'] ?? get_class($job), 'forced');
            }
        }

        return $payload;
    }

    /**
     * Push a new job onto the queue after a delay.
     *
     * @param  \DateTimeInterface|\DateInterval|int  $delay
     * @param  string  $job
     * @param  mixed  $data
     * @param  string|null  $queue
     * @return mixed
     */
    #[\Override]
    public function later($delay, $job, $data = '', $queue = null)
    {
        $args = version_compare(Application::VERSION, '12.11.0', '>=')
            ? [$job, $queue, $data, $delay]
            : [$job, $queue, $data];

        $payload = (new JobPayload($this->createPayload(...$args)))->prepare($job)->value;

        if (method_exists($this, 'enqueueUsing')) {
            return $this->enqueueUsing(
                $job,
                $payload,
                $queue,
                $delay,
                function ($payload, $queue, $delay) use ($job) {
                    $this->event($this->getQueue($queue), new JobPending(
                        $payload, $this->secondsUntil($delay), JobArguments::for($job)
                    ));

                    return tap(parent::laterRaw($delay, $payload, $queue), function () use ($payload, $queue) {
                        $this->event($this->getQueue($queue), new JobPushed($payload));
                    });
                }
            );
        }

        $this->event($this->getQueue($queue), new JobPending(
            $payload, $this->secondsUntil($delay), JobArguments::for($job)
        ));

        return tap(parent::laterRaw($delay, $payload, $queue), function () use ($payload, $queue) {
            $this->event($this->getQueue($queue), new JobPushed($payload));
        });
    }

    /**
     * Pop the next job off of the queue.
     *
     * @param  string|null  $queue
     * @param  int  $index
     * @return \Illuminate\Contracts\Queue\Job|null
     */
    #[\Override]
    public function pop($queue = null, $index = 0)
    {
        return tap(parent::pop($queue, $index), function ($result) use ($queue) {
            if ($result) {
                // Redis already handed the job to this worker, so it must run even if recording that fails...
                rescue(fn () => $this->event($this->getQueue($queue), new JobReserved($result->getReservedJob())));
            }
        });
    }

    /**
     * Retrieve the next job from the queue.
     *
     * @param  string  $queue
     * @param  bool  $block
     * @return array
     */
    #[\Override]
    protected function retrieveNextJob($queue, $block = true)
    {
        if ($this->scanning) {
            $this->scannedQueues[] = $queue;
        }

        return parent::retrieveNextJob($queue, $block && ! $this->scanning);
    }

    /**
     * Determine if popping a job may block while waiting for one to be pushed.
     *
     * @return bool
     */
    public function blocksWhileWaiting()
    {
        return $this->blockFor > 0;
    }

    /**
     * Run the given callback, popping jobs without blocking and noting each queue that is checked.
     *
     * @param  callable  $callback
     * @return mixed
     */
    public function scanWithoutBlocking(callable $callback)
    {
        $this->scanning = true;
        $this->scannedQueues = [];

        try {
            return $callback();
        } finally {
            $this->scanning = false;
        }
    }

    /**
     * Block until a job is pushed onto any of the queues checked by the last scan.
     *
     * @return bool
     */
    public function waitForScannedQueues()
    {
        if (empty($this->scannedQueues)) {
            return false;
        }

        // Redis Cluster rejects a single BLPOP across keys in different hash slots...
        if ($this->usesRedisCluster()) {
            return $this->pollScannedQueues();
        }

        return (bool) $this->getConnection()->blpop(
            array_map(fn ($queue) => $queue.':notify', $this->scannedQueues), $this->blockFor
        );
    }

    /**
     * Check the scanned queues every 100 milliseconds until one has a job or the block time ends.
     *
     * @return bool
     */
    protected function pollScannedQueues()
    {
        $deadline = microtime(true) + $this->blockFor;

        do {
            foreach ($this->scannedQueues as $queue) {
                if ($this->getConnection()->llen($queue) > 0) {
                    return true;
                }
            }

            usleep(100 * 1000);
        } while (microtime(true) < $deadline);

        return false;
    }

    /**
     * Determine if the queue uses a Redis Cluster connection.
     *
     * @return bool
     */
    protected function usesRedisCluster()
    {
        $connection = $this->getConnection();

        return $connection instanceof PhpRedisClusterConnection
            || $connection instanceof PredisClusterConnection;
    }

    /**
     * Migrate the delayed jobs that are ready to the regular queue.
     *
     * @param  string  $from
     * @param  string  $to
     * @return void
     */
    #[\Override]
    public function migrateExpiredJobs($from, $to)
    {
        // Taken before the jobs are moved, so a reservation made after the move is newer...
        $migratedAt = microtime(true);

        return tap(parent::migrateExpiredJobs($from, $to), function ($jobs) use ($from, $to, $migratedAt) {
            $this->event($to, (new JobsMigrated($jobs === false ? [] : $jobs))->from($from)->at($migratedAt));
        });
    }

    /**
     * Delete a reserved job from the queue.
     *
     * @param  string  $queue
     * @param  \Illuminate\Queue\Jobs\RedisJob  $job
     * @return void
     */
    #[\Override]
    public function deleteReserved($queue, $job)
    {
        parent::deleteReserved($queue, $job);

        $this->event($this->getQueue($queue), new JobDeleted($job, $job->getReservedJob()));
    }

    /**
     * Delete a reserved job from the reserved queue and release it.
     *
     * @param  string  $queue
     * @param  \Illuminate\Queue\Jobs\RedisJob  $job
     * @param  int  $delay
     * @return void
     */
    #[\Override]
    public function deleteAndRelease($queue, $job, $delay)
    {
        parent::deleteAndRelease($queue, $job, $delay);

        $this->event($this->getQueue($queue), new JobReleased($job->getReservedJob(), $delay));
    }

    /**
     * Fire the given event if a dispatcher is bound.
     *
     * @param  string  $queue
     * @param  mixed  $event
     * @return void
     */
    protected function event($queue, $event)
    {
        if ($this->container && $this->container->bound(Dispatcher::class)) {
            $queue = Str::replaceFirst('queues:', '', $queue);

            $this->container->make(Dispatcher::class)->dispatch(
                $event->connection($this->getConnectionName())->queue($queue)
            );
        }
    }
}
