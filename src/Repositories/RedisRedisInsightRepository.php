<?php

namespace Laravel\Horizon\Repositories;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Laravel\Horizon\Contracts\RedisInsightRepository;

class RedisRedisInsightRepository implements RedisInsightRepository
{
    use UsesTrendBuckets;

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
     * Keep the given sample of the Redis servers as the latest, for the trends retention period.
     *
     * @param  array  $snapshot
     * @return void
     */
    public function record(array $snapshot)
    {
        $this->connection()->setex(
            'redis_insight:latest', $this->bucketsKept() * $this->interval(), json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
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
