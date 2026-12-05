<?php

namespace Laravel\Horizon\Repositories;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Laravel\Horizon\Contracts\PayloadSizeRepository;
use Laravel\Horizon\LuaScripts;
use Laravel\Horizon\PayloadSizes;

class RedisPayloadSizeRepository implements PayloadSizeRepository
{
    use UsesClusterAwarePipeline, UsesTrendBuckets;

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
     * @return void
     */
    public function recordOn($pipe, $connection, $queue, $job, $bytes)
    {
        $keys = ['payloads:'.$this->bucket()];

        $arguments = [
            ($this->bucketsKept() + 1) * $this->interval(),
            (int) $bytes,
            PayloadSizes::sizeClass($bytes),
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
     * and the number of payloads in each size class of the histogram, smallest first. Job
     * classes and queues are listed with the largest payload first.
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

        foreach ($subjects as $subject => $totals) {
            $subject = json_decode($subject, true);

            if (! is_array($subject) || ($count = (int) ($totals['count'] ?? 0)) === 0) {
                continue;
            }

            $sizes = [
                'count' => $count,
                'bytes' => (int) ($totals['bytes'] ?? 0),
                'average' => (int) round(($totals['bytes'] ?? 0) / $count),
                'max' => (int) ($totals['max'] ?? 0),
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
