<?php

namespace Laravel\Horizon\RedisInsight;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Arr;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Throwable;

class Sampler
{
    /**
     * The Redis factory implementation.
     *
     * @var \Illuminate\Contracts\Redis\Factory
     */
    public $redis;

    /**
     * The Redis servers Horizon uses.
     *
     * @var \Laravel\Horizon\RedisInsight\Connections
     */
    public $connections;

    /**
     * The Redis insight repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\RedisInsightRepository
     */
    public $insights;

    /**
     * Create a new sampler instance.
     *
     * @param  \Illuminate\Contracts\Redis\Factory  $redis
     * @param  \Laravel\Horizon\RedisInsight\Connections  $connections
     * @param  \Laravel\Horizon\Contracts\RedisInsightRepository  $insights
     * @return void
     */
    public function __construct(RedisFactory $redis, Connections $connections, RedisInsightRepository $insights)
    {
        $this->redis = $redis;
        $this->connections = $connections;
        $this->insights = $insights;
    }

    /**
     * Determine if the Redis servers are sampled.
     *
     * @return bool
     */
    public static function enabled()
    {
        return (bool) config('horizon.redis_insight.enabled', true);
    }

    /**
     * Get the number of seconds between two samples across the fleet.
     *
     * @return int
     */
    public static function interval()
    {
        return max(1, (int) config('horizon.redis_insight.interval', 300));
    }

    /**
     * Sample every Redis server Horizon uses and keep the sample as the latest.
     *
     * @return array
     */
    public function sample()
    {
        $started = hrtime(true);

        $snapshot = [
            'sampled_at' => CarbonImmutable::now()->getTimestamp(),
            'connections' => array_map(fn ($server) => $this->sampleServer($server), $this->connections->all()),
            'keyspace' => config('horizon.redis_insight.keyspace_sample', true)
                ? (new KeyspaceSampler($this->redis))->sample()
                : null,
            'queues' => config('horizon.redis_insight.keyspace_sample', true)
                ? app(QueueSizes::class)->sample()
                : [],
        ];

        $snapshot['duration_ms'] = round((hrtime(true) - $started) / 1e6, 1);

        $this->insights->record($snapshot);

        return $snapshot;
    }

    /**
     * Sample the INFO of the given server.
     *
     * The nodes of a cluster are combined. A server whose INFO can not be read, such as a managed
     * server that does not allow it, is marked unavailable with the reason.
     *
     * @param  array  $server
     * @return array
     */
    protected function sampleServer(array $server)
    {
        try {
            $nodes = (new RedisClient($this->redis->connection($server['redis'])))->info();
        } catch (Throwable $e) {
            return $this->unavailable($server, Failure::describe('INFO', $e));
        }

        if (empty($nodes) || collect($nodes)->contains(fn ($info) => ! is_array($info) && ! is_string($info))) {
            return $this->unavailable($server, 'INFO returned nothing');
        }

        $parsed = array_map(fn ($info) => RedisInfo::parse($info), $nodes);

        // A node of a cluster may fill up while the cluster as a whole has room, so each node's memory is kept too...
        return Arr::except($server, 'redis') + [
            'available' => true,
            'unavailable' => null,
            'nodes' => count($nodes),
            'info' => RedisInfo::combine($parsed),
        ] + (count($parsed) > 1 ? [
            'node_memory' => array_map(fn ($info) => Arr::only($info, ['used_memory', 'maxmemory']), $parsed),
        ] : []);
    }

    /**
     * Mark the given server unavailable for the given reason.
     *
     * @param  array  $server
     * @param  string  $reason
     * @return array
     */
    protected function unavailable(array $server, $reason)
    {
        return Arr::except($server, 'redis') + [
            'available' => false,
            'unavailable' => $reason,
            'nodes' => null,
            'info' => null,
        ];
    }
}
