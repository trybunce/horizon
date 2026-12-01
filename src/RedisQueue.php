<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Queue\RedisQueue as BaseQueue;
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

                return $this->pushRaw($payload, $queue);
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
                $this->event($this->getQueue($queue), new JobReserved($result->getReservedJob()));
            }
        });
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
        return tap(parent::migrateExpiredJobs($from, $to), function ($jobs) use ($from, $to) {
            $this->event($to, (new JobsMigrated($jobs === false ? [] : $jobs))->from($from));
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
