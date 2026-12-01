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

class RedisQueue extends BaseQueue
{
    /**
     * The job that last pushed to queue via the "push" method.
     *
     * @var object|string
     */
    protected $lastPushed;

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

        $this->event($this->getQueue($queue), new JobPending($payload->value));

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

        $this->event($this->getQueue($queue), new JobPending($payload->value));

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
                function ($payload, $queue, $delay) {
                    $this->event($this->getQueue($queue), new JobPending($payload));

                    return tap(parent::laterRaw($delay, $payload, $queue), function () use ($payload, $queue) {
                        $this->event($this->getQueue($queue), new JobPushed($payload));
                    });
                }
            );
        }

        $this->event($this->getQueue($queue), new JobPending($payload));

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
        return tap(parent::migrateExpiredJobs($from, $to), function ($jobs) use ($to) {
            $this->event($to, new JobsMigrated($jobs === false ? [] : $jobs));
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
