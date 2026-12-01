<?php

namespace Laravel\Horizon\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Lock;
use Laravel\Horizon\LuaScripts;
use Laravel\Horizon\WaitTimeCalculator;
use Throwable;

class RedisMetricsRepository implements MetricsRepository
{
    /**
     * The Redis connection instance.
     *
     * @var \Illuminate\Contracts\Redis\Factory
     */
    public $redis;

    /**
     * Create a new repository instance.
     *
     * @param  \Illuminate\Contracts\Redis\Factory  $redis
     * @return void
     */
    public function __construct(RedisFactory $redis)
    {
        $this->redis = $redis;
    }

    /**
     * Get all of the class names that have metrics measurements.
     *
     * @return array
     */
    public function measuredJobs()
    {
        $classes = (array) $this->connection()->smembers('measured_jobs');

        return collect($classes)
            ->map(fn ($class) => preg_match('/job:(.*)$/', $class, $matches) ? $matches[1] : $class)
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Get all of the queues that have metrics measurements.
     *
     * @return array
     */
    public function measuredQueues()
    {
        $queues = (array) $this->connection()->smembers('measured_queues');

        return collect($queues)
            ->map(fn ($class) => preg_match('/queue:(.*)$/', $class, $matches) ? $matches[1] : $class)
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Get all of the scheduled tasks that have metrics measurements.
     *
     * @return array
     */
    public function measuredTasks()
    {
        $tasks = (array) $this->connection()->smembers('measured_tasks');

        return collect($tasks)
            ->map(fn ($task) => preg_match('/task:(.*)$/s', $task, $matches) ? $matches[1] : $task)
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Get the jobs processed per minute since the last snapshot.
     *
     * @return float
     */
    public function jobsProcessedPerMinute()
    {
        return round($this->throughput() / $this->minutesSinceLastSnapshot());
    }

    /**
     * Get the application's total throughput since the last snapshot.
     *
     * @return int
     */
    public function throughput()
    {
        return collect($this->measuredQueues())
            ->reduce(fn ($carry, $queue) => $carry + $this->connection()->hget('queue:'.$queue, 'throughput'), 0);
    }

    /**
     * Get the throughput for a given job.
     *
     * @param  string  $job
     * @return int
     */
    public function throughputForJob($job)
    {
        return $this->throughputFor('job:'.$job);
    }

    /**
     * Get the throughput for a given queue.
     *
     * @param  string  $queue
     * @return int
     */
    public function throughputForQueue($queue)
    {
        return $this->throughputFor('queue:'.$queue);
    }

    /**
     * Get the throughput for a given scheduled task.
     *
     * @param  string  $task
     * @return int
     */
    public function throughputForTask($task)
    {
        return $this->throughputFor('task:'.$task);
    }

    /**
     * Get the throughput for a given key.
     *
     * @param  string  $key
     * @return int
     */
    protected function throughputFor($key)
    {
        return (int) $this->connection()->hget($key, 'throughput');
    }

    /**
     * Get the average runtime for a given job in milliseconds.
     *
     * @param  string  $job
     * @return float
     */
    public function runtimeForJob($job)
    {
        return $this->runtimeFor('job:'.$job);
    }

    /**
     * Get the average runtime for a given queue in milliseconds.
     *
     * @param  string  $queue
     * @return float
     */
    public function runtimeForQueue($queue)
    {
        return $this->runtimeFor('queue:'.$queue);
    }

    /**
     * Get the average runtime for a given scheduled task in milliseconds.
     *
     * @param  string  $task
     * @return float
     */
    public function runtimeForTask($task)
    {
        return $this->runtimeFor('task:'.$task);
    }

    /**
     * Get the average runtime for a given key in milliseconds.
     *
     * @param  string  $key
     * @return float
     */
    protected function runtimeFor($key)
    {
        return (float) $this->connection()->hget($key, 'runtime');
    }

    /**
     * Get the moving average wait for a given job in milliseconds.
     *
     * @param  string  $job
     * @return float|null
     */
    public function waitForJob($job)
    {
        return $this->waitFor('job:'.$job);
    }

    /**
     * Get the moving average wait for a given queue in milliseconds.
     *
     * @param  string  $queue
     * @return float|null
     */
    public function waitForQueue($queue)
    {
        return $this->waitFor('queue:'.$queue);
    }

    /**
     * Get the moving average wait for a given key in milliseconds.
     *
     * @param  string  $key
     * @return float|null
     */
    protected function waitFor($key)
    {
        $wait = $this->connection()->hget($key, 'wait');

        return is_numeric($wait) ? (float) $wait : null;
    }

    /**
     * Get the running totals for a given job since metrics were last cleared.
     *
     * @param  string  $job
     * @return array{processed: int, failed: int, timed_out: int, released: int}
     */
    public function totalsForJob($job)
    {
        return $this->totalsFor('job:'.$job);
    }

    /**
     * Get the running totals for a given queue since metrics were last cleared.
     *
     * @param  string  $queue
     * @return array{processed: int, failed: int, timed_out: int, released: int}
     */
    public function totalsForQueue($queue)
    {
        return $this->totalsFor('queue:'.$queue);
    }

    /**
     * Get the running totals for a given scheduled task since metrics were last cleared.
     *
     * @param  string  $task
     * @return array{processed: int, failed: int, timed_out: int, released: int}
     */
    public function totalsForTask($task)
    {
        return $this->totalsFor('task:'.$task);
    }

    /**
     * Get the running totals for a given key.
     *
     * Each total is the closed windows plus the open one, read in one command so a
     * snapshot closing the window at the same time can never count a job twice.
     *
     * @param  string  $key
     * @return array{processed: int, failed: int, timed_out: int, released: int}
     */
    protected function totalsFor($key)
    {
        $counters = ['processed' => 'throughput', 'failed' => 'failed', 'timed_out' => 'timed_out', 'released' => 'released'];

        $values = array_values((array) $this->connection()->hmget($key, [
            ...array_map(fn ($name) => 'total_'.$name, array_keys($counters)), ...array_values($counters),
        ]));

        return collect(array_keys($counters))->mapWithKeys(fn ($name, $index) => [
            $name => (int) ($values[$index] ?? 0) + (int) ($values[$index + count($counters)] ?? 0),
        ])->all();
    }

    /**
     * Get the memory and CPU figures measured for a given job.
     *
     * @param  string  $job
     * @return array{peak_memory: int|null, heap_growth: int|null, total_heap_growth: int, cpu: float|null}
     */
    public function resourcesForJob($job)
    {
        return $this->resourcesFor('job:'.$job);
    }

    /**
     * Get the memory and CPU figures measured for a given queue.
     *
     * @param  string  $queue
     * @return array{peak_memory: int|null, heap_growth: int|null, total_heap_growth: int, cpu: float|null}
     */
    public function resourcesForQueue($queue)
    {
        return $this->resourcesFor('queue:'.$queue);
    }

    /**
     * Get the memory and CPU figures measured for a given key.
     *
     * The peak (bytes) and heap growth (bytes) are those of the open window, the total heap
     * growth includes the closed windows and the CPU time (milliseconds) is a moving average.
     *
     * @param  string  $key
     * @return array{peak_memory: int|null, heap_growth: int|null, total_heap_growth: int, cpu: float|null}
     */
    protected function resourcesFor($key)
    {
        [$peak, $growth, $total, $cpu] = array_values((array) $this->connection()->hmget($key, [
            'peak_memory', 'heap_growth', 'total_heap_growth', 'cpu',
        ])) + [null, null, null, null];

        return [
            'peak_memory' => is_numeric($peak) ? (int) $peak : null,
            'heap_growth' => is_numeric($growth) ? (int) $growth : null,
            'total_heap_growth' => (int) $total + (int) $growth,
            'cpu' => is_numeric($cpu) ? (float) $cpu : null,
        ];
    }

    /**
     * Get the queue that has the longest runtime.
     *
     * @return int
     */
    public function queueWithMaximumRuntime()
    {
        return collect($this->measuredQueues())
            ->sortBy(function ($queue) {
                if ($snapshots = $this->connection()->zrange('snapshot:queue:'.$queue, -1, -1)) {
                    return json_decode($snapshots[0])->runtime;
                }
            })
            ->last();
    }

    /**
     * Get the queue that has the most throughput.
     *
     * @return int
     */
    public function queueWithMaximumThroughput()
    {
        return collect($this->measuredQueues())
            ->sortBy(function ($queue) {
                if ($snapshots = $this->connection()->zrange('snapshot:queue:'.$queue, -1, -1)) {
                    return json_decode($snapshots[0])->throughput;
                }
            })
            ->last();
    }

    /**
     * Increment the metrics information for a job.
     *
     * @param  string  $job
     * @param  float|null  $runtime
     * @param  array{peak_memory: int, heap_growth: int, cpu: float}|null  $resources
     * @return void
     */
    public function incrementJob($job, $runtime, $resources = null)
    {
        $this->connection()->eval(LuaScripts::updateMetrics(), 2,
            'job:'.$job, 'measured_jobs', str_replace(',', '.', (string) $runtime), $this->emaAlpha(),
            ...$this->resourceArguments($resources)
        );
    }

    /**
     * Increment the metrics information for a queue.
     *
     * @param  string  $queue
     * @param  float|null  $runtime
     * @param  array{peak_memory: int, heap_growth: int, cpu: float}|null  $resources
     * @return void
     */
    public function incrementQueue($queue, $runtime, $resources = null)
    {
        $this->connection()->eval(LuaScripts::updateMetrics(), 2,
            'queue:'.$queue, 'measured_queues', str_replace(',', '.', (string) $runtime), $this->emaAlpha(),
            ...$this->resourceArguments($resources)
        );
    }

    /**
     * Get the script arguments for the memory and CPU figures of a job, if it was measured.
     *
     * @param  array{peak_memory: int, heap_growth: int, cpu: float}|null  $resources
     * @return array<int, string>
     */
    protected function resourceArguments($resources)
    {
        if (! is_array($resources)) {
            return [];
        }

        return [
            (string) (int) $resources['peak_memory'],
            (string) (int) $resources['heap_growth'],
            str_replace(',', '.', (string) (float) $resources['cpu']),
        ];
    }

    /**
     * Increment the metrics information for a scheduled task that ran successfully.
     *
     * @param  string  $task
     * @param  float|null  $runtime
     * @return void
     */
    public function incrementTask($task, $runtime)
    {
        $this->connection()->eval(LuaScripts::updateMetrics(), 2,
            'task:'.$task, 'measured_tasks', str_replace(',', '.', (string) $runtime), $this->emaAlpha()
        );
    }

    /**
     * Increment a counter, such as "failed", for a scheduled task.
     *
     * @param  string  $task
     * @param  string  $counter
     * @return void
     */
    public function incrementTaskCounter($task, $counter)
    {
        $this->connection()->eval(LuaScripts::incrementMetricsCounter(), 2,
            'task:'.$task, 'measured_tasks', $counter
        );
    }

    /**
     * Record how long a job waited on its queue before a worker picked it up.
     *
     * @param  string  $job
     * @param  string  $queue
     * @param  float  $wait
     * @return void
     */
    public function recordWait($job, $queue, $wait)
    {
        $this->connection()->eval(LuaScripts::updateWaitMetrics(), 4,
            'job:'.$job, 'measured_jobs', 'queue:'.$queue, 'measured_queues',
            str_replace(',', '.', (string) $wait), $this->emaAlpha()
        );
    }

    /**
     * Increment a counter, such as "failed" or "timed_out", for a job and its queue.
     *
     * @param  string  $job
     * @param  string  $queue
     * @param  string  $counter
     * @return void
     */
    public function incrementCounter($job, $queue, $counter)
    {
        $this->connection()->eval(LuaScripts::incrementMetricsCounter(), 4,
            'job:'.$job, 'measured_jobs', 'queue:'.$queue, 'measured_queues', $counter
        );
    }

    /**
     * Get the weight of the newest value in the moving averages.
     *
     * @return string
     */
    protected function emaAlpha()
    {
        $alpha = min(max((float) config('horizon.metrics.ema_alpha', 0.05), 0), 1);

        return str_replace(',', '.', (string) $alpha);
    }

    /**
     * Get all of the snapshots for the given job.
     *
     * @param  string  $job
     * @return array
     */
    public function snapshotsForJob($job)
    {
        return $this->snapshotsFor('job:'.$job);
    }

    /**
     * Get all of the snapshots for the given queue.
     *
     * @param  string  $queue
     * @return array
     */
    public function snapshotsForQueue($queue)
    {
        return $this->snapshotsFor('queue:'.$queue);
    }

    /**
     * Get all of the snapshots for the given scheduled task.
     *
     * @param  string  $task
     * @return array
     */
    public function snapshotsForTask($task)
    {
        return $this->snapshotsFor('task:'.$task);
    }

    /**
     * Get all of the snapshots for the given key.
     *
     * @param  string  $key
     * @return array
     */
    protected function snapshotsFor($key)
    {
        return collect($this->connection()->zrange('snapshot:'.$key, 0, -1))
            ->map(fn ($snapshot) => (object) json_decode($snapshot, true))
            ->values()
            ->all();
    }

    /**
     * Store a snapshot of the metrics information.
     *
     * @return void
     */
    public function snapshot()
    {
        collect($this->measuredJobs())->each(function ($job) {
            $this->storeSnapshotForJob($job);
        });

        collect($this->measuredQueues())->each(function ($queue) {
            $this->storeSnapshotForQueue($queue);
        });

        collect($this->measuredTasks())->each(function ($task) {
            $this->storeSnapshotForTask($task);
        });

        $this->storeSnapshotTimestamp();
    }

    /**
     * Store a snapshot for the given job.
     *
     * @param  string  $job
     * @return void
     */
    protected function storeSnapshotForJob($job)
    {
        $data = $this->baseSnapshotData($key = 'job:'.$job);

        $this->connection()->zadd(
            'snapshot:'.$key, $time = CarbonImmutable::now()->getTimestamp(), json_encode([
                'throughput' => $data['throughput'],
                'runtime' => $data['runtime'],
                'wait' => $data['wait'],
                'failed' => $data['failed'],
                'timed_out' => $data['timed_out'],
                ...$data['resources'],
                'time' => $time,
            ])
        );

        $this->connection()->zremrangebyrank(
            'snapshot:'.$key, 0, -abs(1 + config('horizon.metrics.trim_snapshots.job', 24))
        );
    }

    /**
     * Store a snapshot for the given queue.
     *
     * @param  string  $queue
     * @return void
     */
    protected function storeSnapshotForQueue($queue)
    {
        $data = $this->baseSnapshotData($key = 'queue:'.$queue);

        $this->connection()->zadd(
            'snapshot:'.$key, $time = CarbonImmutable::now()->getTimestamp(), json_encode([
                'throughput' => $data['throughput'],
                'runtime' => $data['runtime'],
                'wait' => app(WaitTimeCalculator::class)->calculateFor($queue),
                'failed' => $data['failed'],
                'timed_out' => $data['timed_out'],
                ...$data['resources'],
                'time' => $time,
            ])
        );

        $this->connection()->zremrangebyrank(
            'snapshot:'.$key, 0, -abs(1 + config('horizon.metrics.trim_snapshots.queue', 24))
        );
    }

    /**
     * Store a snapshot for the given scheduled task.
     *
     * @param  string  $task
     * @return void
     */
    protected function storeSnapshotForTask($task)
    {
        $data = $this->baseSnapshotData($key = 'task:'.$task);

        $this->connection()->zadd(
            'snapshot:'.$key, $time = CarbonImmutable::now()->getTimestamp(), json_encode([
                'throughput' => $data['throughput'],
                'runtime' => $data['runtime'],
                'failed' => $data['failed'],
                'time' => $time,
            ])
        );

        $this->connection()->zremrangebyrank(
            'snapshot:'.$key, 0, -abs(1 + config('horizon.metrics.trim_snapshots.task', 24))
        );
    }

    /**
     * Get the base snapshot data for a given key and start a new window.
     *
     * The counters are added to the running totals and start over, while the moving averages carry on.
     * The memory and CPU figures are only part of the snapshot once the key has been measured.
     *
     * @param  string  $key
     * @return array
     */
    protected function baseSnapshotData($key)
    {
        $snapshot = $this->connection()->eval(LuaScripts::snapshotMetrics(), 1, $key);

        $snapshot = is_array($snapshot) ? array_values($snapshot) : [];

        return [
            'throughput' => is_numeric($snapshot[0] ?? null) ? (int) $snapshot[0] : null,
            'runtime' => is_numeric($snapshot[1] ?? null) ? (float) $snapshot[1] : null,
            'wait' => is_numeric($snapshot[2] ?? null) ? (float) $snapshot[2] : null,
            'failed' => (int) ($snapshot[3] ?? 0),
            'timed_out' => (int) ($snapshot[4] ?? 0),
            'resources' => is_numeric($snapshot[8] ?? null) ? [
                'peak_memory' => is_numeric($snapshot[6] ?? null) ? (int) $snapshot[6] : null,
                'heap_growth' => is_numeric($snapshot[7] ?? null) ? (int) $snapshot[7] : null,
                'cpu' => (float) $snapshot[8],
            ] : [],
        ];
    }

    /**
     * Get the number of minutes passed since the last snapshot.
     *
     * @return float
     */
    protected function minutesSinceLastSnapshot()
    {
        $lastSnapshotAt = (int) ($this->connection()->get('last_snapshot_at')
            ?: $this->storeSnapshotTimestamp());

        return max(
            (CarbonImmutable::now()->getTimestamp() - $lastSnapshotAt) / 60, 1
        );
    }

    /**
     * Store the current timestamp as the "last snapshot timestamp".
     *
     * @return int
     */
    protected function storeSnapshotTimestamp()
    {
        return tap(CarbonImmutable::now()->getTimestamp(), function ($timestamp) {
            $this->connection()->set('last_snapshot_at', $timestamp);
        });
    }

    /**
     * Attempt to acquire a lock to monitor the queue wait times.
     *
     * @return bool
     */
    public function acquireWaitTimeMonitorLock()
    {
        return app(Lock::class)->get('monitor:time-to-clear');
    }

    /**
     * Clear the metrics for a key.
     *
     * @param  string  $key
     * @return void
     */
    public function forget($key)
    {
        $this->connection()->del($key);
    }

    /**
     * Delete all stored metrics information.
     *
     * @return void
     */
    public function clear()
    {
        $this->forget('last_snapshot_at');
        $this->forget('measured_jobs');
        $this->forget('measured_queues');
        $this->forget('measured_tasks');
        $this->forget('metrics:snapshot');

        $connection = $this->connection();

        // phpredis 6.1+ requires the SCAN cursor to start as null, while predis and older phpredis expect "0"...
        $defaultCursorValue = match (true) {
            $connection instanceof PhpRedisConnection && version_compare(phpversion('redis'), '6.1.0', '>=') => null,
            default => '0',
        };

        foreach (['queue:*', 'job:*', 'task:*', 'snapshot:*'] as $pattern) {
            $cursor = $defaultCursorValue;

            do {
                $scanResult = $connection->scan(
                    $cursor, ['match' => $this->snapshotPatternToMatch($pattern)]
                );

                if (! is_array($scanResult)) {
                    break;
                }

                [$cursor, $keys] = $scanResult;

                foreach ($keys ?? [] as $key) {
                    $this->forget(Str::after($key, config('horizon.prefix')));
                }
            } while (((string) $cursor) !== $defaultCursorValue);
        }
    }

    /**
     * Get the Redis SCAN match pattern for the given metric pattern.
     *
     * @param  string  $pattern
     * @return string
     */
    protected function snapshotPatternToMatch($pattern)
    {
        return $this->usesPhpRedisScanPrefix()
            ? $pattern
            : config('horizon.prefix').$pattern;
    }

    /**
     * Determine if PhpRedis prefixes SCAN patterns itself.
     *
     * @return bool
     */
    protected function usesPhpRedisScanPrefix()
    {
        if (! defined('Redis::OPT_SCAN') || ! defined('Redis::SCAN_PREFIX')) {
            return false;
        }

        $connection = $this->connection();

        if (! method_exists($connection, 'client')) {
            return false;
        }

        $client = $connection->client();

        if (! is_object($client) || ! method_exists($client, 'getOption')) {
            return false;
        }

        try {
            return (int) $client->getOption(\Redis::OPT_SCAN) === \Redis::SCAN_PREFIX;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Get the Redis connection instance.
     *
     * @return \Illuminate\Redis\Connections\Connection
     */
    public function connection()
    {
        return $this->redis->connection('horizon');
    }
}
