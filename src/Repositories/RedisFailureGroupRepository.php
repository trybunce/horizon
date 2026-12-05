<?php

namespace Laravel\Horizon\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\FailureFingerprint;

class RedisFailureGroupRepository implements FailureGroupRepository
{
    use UsesClusterAwarePipeline;

    /**
     * The number of characters of the sample message kept with a group.
     *
     * @var int
     */
    const MESSAGE_LENGTH = 1000;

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
     * Record the given failed job in the group of its fingerprint.
     *
     * The group, its jobs and its queues expire when no job failed in it for the failed job retention,
     * as the jobs themselves are gone by then.
     *
     * @param  \Laravel\Horizon\FailureFingerprint  $fingerprint
     * @param  string  $id
     * @param  string  $queue
     * @return string
     */
    public function record(FailureFingerprint $fingerprint, $id, $queue)
    {
        $key = $this->key($fingerprint->hash);
        $now = CarbonImmutable::now();

        $results = $this->pipeline(function ($pipe) use ($fingerprint, $id, $queue, $key, $now) {
            $pipe->hsetnx($key, 'first_seen', $now->getTimestamp());

            $pipe->hmset($key, [
                'job' => $fingerprint->job,
                'exception' => $fingerprint->exception,
                'message' => mb_substr($fingerprint->message, 0, static::MESSAGE_LENGTH),
                'frame' => $fingerprint->frame,
                'last_seen' => $now->getTimestamp(),
                'state' => 'open',
            ]);

            $pipe->hincrby($key, 'count', 1);
            $pipe->sadd($key.':queues', $queue);
            $pipe->zadd($key.':jobs', $now->format('U.u'), $id);

            foreach ([$key, $key.':queues', $key.':jobs'] as $groupKey) {
                $pipe->expire($groupKey, $this->retention());
            }

            $pipe->zadd('failure_groups', $now->getTimestamp(), $fingerprint->hash);
        });

        return $this->wasSet($results[0]) ? 'new' : 'seen';
    }

    /**
     * Find the group with the given fingerprint.
     *
     * @param  string  $fingerprint
     * @return object|null
     */
    public function find($fingerprint)
    {
        return $this->findMany([$fingerprint])[0];
    }

    /**
     * Find the groups with the given fingerprints, with null for each group that does not exist.
     *
     * @param  array<int, string>  $fingerprints
     * @return array<int, object|null>
     */
    protected function findMany(array $fingerprints)
    {
        $fingerprints = array_values($fingerprints);

        if (empty($fingerprints)) {
            return [];
        }

        $results = array_values($this->pipeline(function ($pipe) use ($fingerprints) {
            foreach ($fingerprints as $fingerprint) {
                $pipe->hgetall($this->key($fingerprint));
                $pipe->smembers($this->key($fingerprint).':queues');
            }
        }));

        return array_map(
            fn ($index) => $this->toGroup($fingerprints[$index], $results[$index * 2], $results[$index * 2 + 1]),
            array_keys($fingerprints)
        );
    }

    /**
     * Make a group from its stored attributes and queues.
     *
     * @param  string  $fingerprint
     * @param  mixed  $attributes
     * @param  mixed  $queues
     * @return object|null
     */
    protected function toGroup($fingerprint, $attributes, $queues)
    {
        if (! is_array($attributes) || ! isset($attributes['job'])) {
            return null;
        }

        $queues = array_values(array_filter((array) $queues, 'is_string'));

        sort($queues);

        return (object) [
            'fingerprint' => $fingerprint,
            'job' => $attributes['job'],
            'exception' => $attributes['exception'] ?? '',
            'message' => $attributes['message'] ?? '',
            'frame' => $attributes['frame'] ?? '',
            'queues' => $queues,
            'count' => (int) ($attributes['count'] ?? 0),
            'first_seen' => (int) ($attributes['first_seen'] ?? 0),
            'last_seen' => (int) ($attributes['last_seen'] ?? 0),
            'state' => $attributes['state'] ?? 'open',
        ];
    }

    /**
     * Determine if the result of a HSETNX command means the field was set.
     *
     * @param  mixed  $result
     * @return bool
     */
    protected function wasSet($result)
    {
        return $result === true || (int) $result === 1;
    }

    /**
     * Get the number of seconds groups are kept after their last failure, the failed job retention.
     *
     * @return int
     */
    protected function retention()
    {
        return max(1, (int) config('horizon.trim.failed', 10080)) * 60;
    }

    /**
     * Get the key of the group with the given fingerprint.
     *
     * @param  string  $fingerprint
     * @return string
     */
    protected function key($fingerprint)
    {
        return 'failure_group:'.$fingerprint;
    }

    /**
     * Get the Redis connection instance.
     *
     * @return \Illuminate\Redis\Connections\Connection
     */
    protected function connection()
    {
        return $this->redis->connection('horizon');
    }
}
