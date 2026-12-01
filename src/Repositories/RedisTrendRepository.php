<?php

namespace Laravel\Horizon\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Laravel\Horizon\Contracts\TrendRepository;
use Laravel\Horizon\Lock;
use Laravel\Horizon\WaitTimeCalculator;

class RedisTrendRepository implements TrendRepository
{
    /**
     * The Redis connection instance.
     *
     * @var \Illuminate\Contracts\Redis\Factory
     */
    public $redis;

    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queue;

    /**
     * The wait time calculator instance.
     *
     * @var \Laravel\Horizon\WaitTimeCalculator
     */
    public $waitTime;

    /**
     * The bucket this process last tried to sample.
     *
     * @var int|null
     */
    protected $lastBucket;

    /**
     * The series stored for each queue.
     *
     * @var array<int, string>
     */
    protected $series = ['workload', 'wait', 'failures'];

    /**
     * Create a new repository instance.
     *
     * @param  \Illuminate\Contracts\Redis\Factory  $redis
     * @param  \Illuminate\Contracts\Queue\Factory  $queue
     * @param  \Laravel\Horizon\WaitTimeCalculator  $waitTime
     * @return void
     */
    public function __construct(RedisFactory $redis, QueueFactory $queue, WaitTimeCalculator $waitTime)
    {
        $this->redis = $redis;
        $this->queue = $queue;
        $this->waitTime = $waitTime;
    }

    /**
     * Sample the workload and wait of every queue, once per interval across all masters.
     *
     * @return bool
     */
    public function sample()
    {
        $bucket = $this->bucket();

        if ($bucket === $this->lastBucket) {
            return false;
        }

        $this->lastBucket = $bucket;

        if (! app(Lock::class)->get('trends:sampled:'.$bucket, $this->interval())) {
            return false;
        }

        $workload = $wait = [];

        foreach ($this->waitTime->waits() as $queue => $waits) {
            [$connection, $queueName] = explode(':', $queue, 2);

            $field = $bucket.':'.$queueName;

            $workload[$field] = ($workload[$field] ?? 0) + $this->queue->connection($connection)->readyNow($queueName);

            if (! is_null($waits['actual'])) {
                $wait[$field] = max($wait[$field] ?? 0, $waits['actual']);
            }
        }

        $this->connection()->zadd('trends:buckets', $bucket, $bucket);

        if ($workload) {
            $this->connection()->hmset('trends:workload', $workload);
        }

        if ($wait) {
            $this->connection()->hmset('trends:wait', $wait);
        }

        $this->prune($this->oldestBucket($bucket));

        return true;
    }

    /**
     * Count a failed job on the given queue in the current interval.
     *
     * @param  string  $queue
     * @return void
     */
    public function recordFailure($queue)
    {
        $this->connection()->hincrby('trends:failures', $this->bucket().':'.$queue, 1);
    }

    /**
     * Get the trends of every queue over the retention period.
     *
     * Buckets without a sample are null. Failures are zero in sampled buckets without any.
     *
     * @return array{labels: array<int, int>, workload: object, wait: object, failures: object}
     */
    public function get()
    {
        $labels = range($this->oldestBucket($current = $this->bucket()), $current, $this->interval());

        $sampled = array_map('intval', (array) $this->connection()->zrangebyscore('trends:buckets', $labels[0], $current));

        $values = collect($this->series)->mapWithKeys(function ($series) {
            $values = [];

            foreach ((array) $this->connection()->hgetall('trends:'.$series) as $field => $value) {
                [$bucket, $queue] = explode(':', $field, 2);

                $values[$queue][(int) $bucket] = is_numeric($value) ? $value + 0 : null;
            }

            return [$series => $values];
        });

        $queues = $values->flatMap(fn ($values) => array_keys($values))->unique()->sort()->values();

        return ['labels' => $labels] + $values->map(function ($values, $series) use ($queues, $labels, $sampled) {
            return (object) $queues->mapWithKeys(fn ($queue) => [
                $queue => array_map(
                    fn ($bucket) => $values[$queue][$bucket] ?? ($series === 'failures' && in_array($bucket, $sampled) ? 0 : null),
                    $labels
                ),
            ])->all();
        })->all();
    }

    /**
     * Delete the samples and failures of the buckets before the given one.
     *
     * @param  int  $oldest
     * @return void
     */
    protected function prune($oldest)
    {
        foreach ($this->series as $series) {
            $fields = array_filter(
                (array) $this->connection()->hkeys('trends:'.$series),
                fn ($field) => (int) explode(':', $field, 2)[0] < $oldest
            );

            if ($fields) {
                $this->connection()->hdel('trends:'.$series, ...$fields);
            }
        }

        $this->connection()->zremrangebyscore('trends:buckets', '-inf', '('.$oldest);
    }

    /**
     * Get the start of the bucket the current time falls in.
     *
     * @return int
     */
    protected function bucket()
    {
        return intdiv(CarbonImmutable::now()->getTimestamp(), $this->interval()) * $this->interval();
    }

    /**
     * Get the oldest bucket kept when the given bucket is the current one.
     *
     * @param  int  $current
     * @return int
     */
    protected function oldestBucket($current)
    {
        $buckets = (int) floor(max((float) config('horizon.trends.retention', 24), 0) * 3600 / $this->interval());

        return $current - (max($buckets, 1) - 1) * $this->interval();
    }

    /**
     * Get the length of a bucket in seconds.
     *
     * @return int
     */
    protected function interval()
    {
        return max((int) config('horizon.trends.interval', 15), 1) * 60;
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
