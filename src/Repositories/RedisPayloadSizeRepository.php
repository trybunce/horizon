<?php

namespace Laravel\Horizon\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Laravel\Horizon\Contracts\PayloadSizeRepository;
use Laravel\Horizon\LuaScripts;
use Laravel\Horizon\PayloadSizes;

class RedisPayloadSizeRepository implements PayloadSizeRepository
{
    use UsesClusterAwarePipeline, UsesTrendBuckets;

    /**
     * The most recent large payloads that are kept.
     *
     * @var int
     */
    const LARGE_PAYLOADS_KEPT = 1000;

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
     * Add the recording of a pushed payload's size to the given pipeline or transaction.
     *
     * The pipeline must belong to the "horizon" connection, as the job repository's does, so
     * the size is stored in the same round trip as the pushed job.
     *
     * @param  mixed  $pipe
     * @param  string  $connection
     * @param  string  $queue
     * @param  string  $job
     * @param  int  $bytes
     * @param  string|null  $id
     * @return void
     */
    public function recordOn($pipe, $connection, $queue, $job, $bytes, $id = null)
    {
        $keys = ['payloads:'.$this->bucket(), 'payloads:large', 'payloads:max'];

        $now = CarbonImmutable::now()->getTimestamp();

        $arguments = [
            ($this->bucketsKept() + 1) * $this->interval(),
            (int) $bytes,
            PayloadSizes::sizeClass($bytes),
            PayloadSizes::isLarge($bytes) ? '1' : '0',
            $now,
            json_encode([
                'id' => $id, 'job' => (string) $job, 'connection' => (string) $connection,
                'queue' => (string) $queue, 'bytes' => (int) $bytes, 'at' => $now,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            static::LARGE_PAYLOADS_KEPT,
            $this->subject(['job', (string) $job]),
            $this->subject(['queue', (string) $connection, (string) $queue]),
        ];

        // PhpRedis takes the keys and arguments of EVAL as one array, followed by the number of keys...
        if ($pipe instanceof \Redis || $pipe instanceof \RedisCluster) {
            $pipe->eval(LuaScripts::recordPayloadSize(), [...$keys, ...$arguments], count($keys));
        } else {
            $pipe->eval(LuaScripts::recordPayloadSize(), count($keys), ...$keys, ...$arguments);
        }
    }

    /**
     * Get the sizes of the payloads pushed over the trends window, per job class and per queue.
     *
     * Each row holds the number of payloads, their total, average and largest size in bytes,
     * the largest size ever recorded, the number of large payloads and the number of payloads
     * in each size class of the histogram, smallest first. Job classes and queues are listed
     * with the largest payload of the window first.
     *
     * @return array{jobs: array<int, array>, queues: array<int, array>}
     */
    public function sizes()
    {
        $subjects = [];

        foreach ($this->readBuckets() as $hash) {
            foreach ($hash as $field => $value) {
                [$measure, $subject] = explode(':', $field, 2) + [1 => null];

                if (is_null($subject)) {
                    continue;
                }

                $totals = &$subjects[$subject];

                $totals[$measure] = $measure === 'max'
                    ? max($totals[$measure] ?? 0, (int) $value)
                    : ($totals[$measure] ?? 0) + (int) $value;

                unset($totals);
            }
        }

        $rows = ['jobs' => [], 'queues' => []];

        $lifetime = $this->connection()->hgetall('payloads:max') ?: [];

        foreach ($subjects as $field => $totals) {
            $subject = json_decode($field, true);

            if (! is_array($subject) || ($count = (int) ($totals['count'] ?? 0)) === 0) {
                continue;
            }

            $sizes = [
                'count' => $count,
                'bytes' => (int) ($totals['bytes'] ?? 0),
                'average' => (int) round(($totals['bytes'] ?? 0) / $count),
                'max' => (int) ($totals['max'] ?? 0),
                'lifetime_max' => max((int) ($lifetime[$field] ?? 0), (int) ($totals['max'] ?? 0)),
                'large' => (int) ($totals['large'] ?? 0),
                'histogram' => array_map(
                    fn ($index) => (int) ($totals['h'.$index] ?? 0), array_keys(array_values(PayloadSizes::CLASSES))
                ),
            ];

            match ($subject[0] ?? null) {
                'job' => $rows['jobs'][] = ['name' => (string) $subject[1]] + $sizes,
                'queue' => $rows['queues'][] = ['connection' => (string) $subject[1], 'queue' => (string) $subject[2]] + $sizes,
                default => null,
            };
        }

        return array_map(function ($rows) {
            usort($rows, fn ($a, $b) => [$b['max'], $b['count']] <=> [$a['max'], $a['count']]);

            return $rows;
        }, $rows);
    }

    /**
     * Get the large payloads pushed since the given time, newest first.
     *
     * Large payloads are kept for the trends retention period and one interval more, up to the
     * most recent thousand.
     *
     * @param  int  $since
     * @param  int|null  $limit
     * @return array<int, array{id: string|null, job: string, connection: string, queue: string, bytes: int, at: int}>
     */
    public function largePayloads($since, $limit = null)
    {
        $options = is_null($limit) ? [] : ['limit' => [0, max(0, (int) $limit)]];

        return collect($this->connection()->zrevrangebyscore('payloads:large', '+inf', (int) $since, $options) ?: [])
            ->map(fn ($entry) => json_decode($entry, true))
            ->filter(fn ($entry) => is_array($entry))
            ->values()
            ->all();
    }

    /**
     * Read the payload sizes hash of every kept trend bucket.
     *
     * @return array<int, array<string, string>>
     */
    protected function readBuckets()
    {
        $buckets = $this->buckets();

        return array_map(
            fn ($hash) => is_array($hash) ? $hash : [],
            array_values($this->pipeline(function ($pipe) use ($buckets) {
                foreach ($buckets as $bucket) {
                    $pipe->hgetall('payloads:'.$bucket);
                }
            }))
        );
    }

    /**
     * Encode the given subject for a hash field.
     *
     * @param  array<int, string>  $subject
     * @return string
     */
    protected function subject(array $subject)
    {
        return json_encode($subject, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
