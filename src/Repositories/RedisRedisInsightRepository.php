<?php

namespace Laravel\Horizon\Repositories;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\LuaScripts;

class RedisRedisInsightRepository implements RedisInsightRepository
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
     * Keep the given sample of the Redis servers as the latest and add it to the current trend bucket.
     *
     * The latest sample is kept for the trends retention period. The bucket keeps the highest
     * memory used and fragmentation, the memory limit and the keys evicted and expired since
     * the previous sample of each server. Without a previous sample, none are counted.
     *
     * @param  array  $snapshot
     * @return void
     */
    public function record(array $snapshot)
    {
        $previous = collect($this->latest()['connections'] ?? [])->keyBy('name');

        foreach ($snapshot['connections'] ?? [] as $server) {
            if (($server['available'] ?? false) && is_array($server['info'] ?? null)) {
                $this->recordTrends($server, $previous[$server['name']]['info'] ?? null);
            }
        }

        $this->connection()->setex(
            'redis_insight:latest', $this->bucketsKept() * $this->interval(), json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
    }

    /**
     * Add the given sample of a server to the current trend bucket.
     *
     * @param  array  $server
     * @param  array|null  $previous
     * @return void
     */
    protected function recordTrends(array $server, $previous)
    {
        $info = $server['info'];

        $updates = [['add', 'samples', 1]];

        foreach (['used_memory' => 'max', 'maxmemory' => 'set', 'mem_fragmentation_ratio' => 'max'] as $field => $operation) {
            if (! is_null($info[$field] ?? null)) {
                $updates[] = [$operation, $field, $info[$field]];
            }
        }

        foreach (['evicted_keys' => 'evicted', 'expired_keys' => 'expired'] as $field => $measure) {
            $updates[] = ['add', $measure, $this->since($info[$field] ?? null, $previous[$field] ?? null, ($server['nodes'] ?? 1) > 1)];
        }

        $arguments = [];

        foreach ($updates as [$operation, $measure, $value]) {
            array_push($arguments, $operation, $measure.':'.json_encode((string) $server['name']), is_float($value) ? str_replace(',', '.', (string) $value) : (string) $value);
        }

        $this->connection()->eval(
            LuaScripts::updateInsights(), 1, 'redis_insight:'.$this->bucket(), ($this->bucketsKept() + 1) * $this->interval(), ...$arguments
        );
    }

    /**
     * Get how much a counter of INFO grew since its previous value.
     *
     * A counter lower than before was reset by a restart, so all of it is new. The counter of a
     * cluster is the sum of its nodes, so it drops when a single node restarts or fails over,
     * while the other nodes' counts are not new. Nothing is counted then.
     *
     * @param  int|null  $current
     * @param  int|null  $previous
     * @param  bool  $cluster
     * @return int
     */
    protected function since($current, $previous, $cluster = false)
    {
        if (is_null($current) || is_null($previous)) {
            return 0;
        }

        if ($current >= $previous) {
            return $current - $previous;
        }

        return $cluster ? 0 : $current;
    }

    /**
     * Get the memory and evictions of each server over the trends window.
     *
     * Buckets without a sample of a server are null. The evicted and expired keys are those
     * counted in each bucket, zero when the server was sampled without any.
     *
     * @return array{labels: array<int, int>, connections: object}
     */
    public function trends()
    {
        $labels = $this->buckets();

        $hashes = array_values($this->pipeline(function ($pipe) use ($labels) {
            foreach ($labels as $bucket) {
                $pipe->hgetall('redis_insight:'.$bucket);
            }
        }));

        $servers = [];

        foreach ($hashes as $index => $hash) {
            foreach (is_array($hash) ? $hash : [] as $field => $value) {
                [$measure, $name] = explode(':', $field, 2) + [1 => 'null'];

                $servers[(string) json_decode($name)][$measure][$index] = $value + 0;
            }
        }

        ksort($servers);

        return [
            'labels' => $labels,
            'connections' => (object) array_map(function ($measures) use ($labels) {
                $series = fn ($measure, $sampledDefault = null) => array_map(
                    fn ($index) => $measures[$measure][$index] ?? (isset($measures['samples'][$index]) ? $sampledDefault : null),
                    array_keys($labels)
                );

                return [
                    'used_memory' => array_map(fn ($value) => is_null($value) ? null : (int) $value, $series('used_memory')),
                    'maxmemory' => array_map(fn ($value) => is_null($value) ? null : (int) $value, $series('maxmemory')),
                    'fragmentation' => $series('mem_fragmentation_ratio'),
                    'evicted' => array_map(fn ($value) => is_null($value) ? null : (int) $value, $series('evicted', 0)),
                    'expired' => array_map(fn ($value) => is_null($value) ? null : (int) $value, $series('expired', 0)),
                ];
            }, $servers),
        ];
    }

    /**
     * Get the latest sample of the Redis servers, if one was taken.
     *
     * @return array|null
     */
    public function latest()
    {
        $snapshot = json_decode((string) $this->connection()->get('redis_insight:latest'), true);

        return is_array($snapshot) ? $snapshot : null;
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
