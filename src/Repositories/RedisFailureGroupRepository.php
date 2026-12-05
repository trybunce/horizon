<?php

namespace Laravel\Horizon\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\FailureFingerprint;

class RedisFailureGroupRepository implements FailureGroupRepository
{
    use UsesClusterAwarePipeline, UsesTrendBuckets;

    /**
     * The number of characters of the sample message kept with a group.
     *
     * @var int
     */
    const MESSAGE_LENGTH = 1000;

    /**
     * The number of seconds of each bucket of failures counted for the sparkline.
     *
     * @var int
     */
    const BUCKET_LENGTH = 600;

    /**
     * The number of buckets of failures kept for the sparkline, one day.
     *
     * @var int
     */
    const BUCKETS_KEPT = 144;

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
     * The failure is also counted in its ten minute bucket. The group, its jobs, queues and buckets
     * expire when no job failed in it for the failed job retention, as the jobs are gone by then.
     * The failed job keeps its fingerprint and its exception's class and message. When a new group
     * takes the number of groups beyond the limit, the least recently seen groups are dropped.
     * A resolved group that fails again is open once more and marked as regressed.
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
            $pipe->hget($key, 'state');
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

            $pipe->hincrby($key.':buckets', $bucket = $this->bucket(), 1);
            $pipe->hdel($key.':buckets', $this->oldestBucket($bucket) - $this->interval());

            foreach ([$key, $key.':queues', $key.':jobs', $key.':buckets'] as $groupKey) {
                $pipe->expire($groupKey, $this->retention());
            }

            $pipe->zadd('failure_groups', $now->getTimestamp(), $fingerprint->hash);
            $pipe->zincrby('failure_groups:count', 1, $fingerprint->hash);
            $pipe->zrem('failure_groups:resolved', $fingerprint->hash);

            // The failed job was just stored with the same expiration, which is set again in case it was not...
            $pipe->hmset($id, [
                'fingerprint' => $fingerprint->hash,
                'exception_class' => $fingerprint->exception,
                'exception_message' => mb_substr($fingerprint->message, 0, static::MESSAGE_LENGTH),
            ]);

            $pipe->expire($id, $this->retention());

            $pipe->zcard('failure_groups');
        });

        if ($this->wasSet($results[1])) {
            $this->dropBeyondLimit((int) end($results));

            return 'new';
        }

        if ($results[0] !== 'resolved') {
            return 'seen';
        }

        $this->connection()->hmset($key, ['regressed' => 1, 'regressed_at' => $now->getTimestamp()]);

        return 'regressed';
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
     * Get a page of groups matching the filters after the given index, the most recently seen or the most failed first.
     *
     * Each group has the index it was found at, which the next page starts after. The "job" filter
     * matches part of the job's name, ignoring case, and "since" the groups seen since the time.
     *
     * @param  int|null  $afterIndex
     * @param  int  $limit
     * @param  string  $sort  "last_seen" or "count"
     * @param  array{job?: string, queue?: string, state?: string, since?: int}  $filters
     * @return \Illuminate\Support\Collection
     */
    public function paginate($afterIndex = null, $limit = 50, $sort = 'last_seen', array $filters = [])
    {
        $index = max(-1, (int) ($afterIndex ?? -1)) + 1;
        $limit = max(1, (int) $limit);
        $size = empty($filters) ? $limit : max($limit, 200);
        $key = $sort === 'count' ? 'failure_groups:count' : 'failure_groups';
        $groups = [];

        while (count($groups) < $limit &&
            ! empty($fingerprints = $this->connection()->zrevrange($key, $index, $index + $size - 1) ?: [])) {
            foreach ($this->findMany($fingerprints) as $group) {
                // The groups seen before the "since" time all come after the first one when sorted by time...
                if ($group && $key === 'failure_groups' && $group->last_seen < (int) ($filters['since'] ?? 0)) {
                    break 2;
                }

                // Groups that expired before they were trimmed are skipped...
                if ($group && $this->matches($group, $filters)) {
                    $group->index = $index;

                    $groups[] = $group;
                }

                $index++;

                if (count($groups) === $limit) {
                    break;
                }
            }
        }

        return collect($groups);
    }

    /**
     * Determine if the given group matches the given filters.
     *
     * @param  object  $group
     * @param  array{job?: string, queue?: string, state?: string, since?: int}  $filters
     * @return bool
     */
    protected function matches($group, array $filters)
    {
        return (! isset($filters['job']) || Str::contains($group->job, $filters['job'], true)) &&
            (! isset($filters['queue']) || in_array($filters['queue'], $group->queues, true)) &&
            (! isset($filters['state']) || $group->state === $filters['state']) &&
            (! isset($filters['since']) || $group->last_seen >= (int) $filters['since']);
    }

    /**
     * Get the IDs of the jobs of the given group that failed between the given times, newest first.
     *
     * @param  string  $fingerprint
     * @param  int  $offset
     * @param  int  $limit
     * @param  int|float|null  $since
     * @param  int|float|null  $until
     * @return array<int, string>
     */
    public function jobIds($fingerprint, $offset = 0, $limit = 50, $since = null, $until = null)
    {
        return $this->connection()->zrevrangebyscore(
            $this->key($fingerprint).':jobs',
            is_null($until) ? '+inf' : (float) $until,
            is_null($since) ? '-inf' : (float) $since,
            ['limit' => ['offset' => max(0, (int) $offset), 'count' => max(1, (int) $limit)]]
        ) ?: [];
    }

    /**
     * Count the jobs of the given group that failed between the given times.
     *
     * @param  string  $fingerprint
     * @param  int|float|null  $since
     * @param  int|float|null  $until
     * @return int
     */
    public function countJobs($fingerprint, $since = null, $until = null)
    {
        return (int) $this->connection()->zcount(
            $this->key($fingerprint).':jobs',
            is_null($since) ? '-inf' : (float) $since,
            is_null($until) ? '+inf' : (float) $until
        );
    }

    /**
     * Get the fingerprint and the exception's class and message kept with each of the given failed jobs.
     *
     * @param  array<int, string>  $ids
     * @return array<string, array{fingerprint: string|null, exception: string|null, message: string|null}>
     */
    public function failures(array $ids)
    {
        $ids = array_values($ids);

        $results = array_values($this->pipeline(function ($pipe) use ($ids) {
            foreach ($ids as $id) {
                $pipe->hmget($id, ['fingerprint', 'exception_class', 'exception_message']);
            }
        }));

        $failures = [];

        foreach ($ids as $index => $id) {
            [$fingerprint, $exception, $message] = array_map(
                fn ($value) => is_string($value) ? $value : null,
                array_pad(array_values((array) ($results[$index] ?? [])), 3, null)
            );

            $failures[$id] = ['fingerprint' => $fingerprint, 'exception' => $exception, 'message' => $message];
        }

        return $failures;
    }

    /**
     * Count the groups that are open and resolved.
     *
     * Groups that expired before they were trimmed are not counted.
     *
     * @return array{open: int, resolved: int}
     */
    public function counts()
    {
        $since = CarbonImmutable::now()->getTimestamp() - $this->retention();

        [$total, $resolved] = array_map('intval', array_values($this->pipeline(function ($pipe) use ($since) {
            $pipe->zcount('failure_groups', $since, '+inf');
            $pipe->zcount('failure_groups:resolved', $since, '+inf');
        })));

        return ['open' => max(0, $total - $resolved), 'resolved' => $resolved];
    }

    /**
     * Get the open groups that started, or came back after they were resolved, at or after the given UNIX time.
     *
     * @param  int  $timestamp
     * @return array<int, object>
     */
    public function openedSince($timestamp)
    {
        $fingerprints = $this->connection()->zrevrangebyscore('failure_groups', '+inf', (int) $timestamp) ?: [];

        return array_values(array_filter($this->findMany($fingerprints), fn ($group) => $group && $group->state === 'open' && (
            $group->first_seen >= $timestamp || ($group->regressed && $group->regressed_at >= $timestamp)
        )));
    }

    /**
     * Mark the group with the given fingerprint as resolved.
     *
     * @param  string  $fingerprint
     * @return bool
     */
    public function resolve($fingerprint)
    {
        if (is_null($group = $this->find($fingerprint))) {
            return false;
        }

        $this->pipeline(function ($pipe) use ($group) {
            $key = $this->key($group->fingerprint);

            $pipe->hmset($key, [
                'state' => 'resolved',
                'resolved_at' => CarbonImmutable::now()->getTimestamp(),
                'regressed' => 0,
            ]);

            $pipe->hdel($key, 'regressed_at');

            // Set the expiration again, in case the group expired since it was read...
            $pipe->expire($key, $this->remainingRetention($group));

            $pipe->zadd('failure_groups:resolved', $group->last_seen, $group->fingerprint);
        });

        return true;
    }

    /**
     * Mark the group with the given fingerprint as open again.
     *
     * @param  string  $fingerprint
     * @return bool
     */
    public function reopen($fingerprint)
    {
        if (is_null($group = $this->find($fingerprint))) {
            return false;
        }

        $this->pipeline(function ($pipe) use ($group) {
            $key = $this->key($group->fingerprint);

            $pipe->hmset($key, ['state' => 'open', 'regressed' => 0]);
            $pipe->hdel($key, 'resolved_at');
            $pipe->expire($key, $this->remainingRetention($group));

            $pipe->zrem('failure_groups:resolved', $group->fingerprint);
        });

        return true;
    }

    /**
     * Delete the group with the given fingerprint, leaving its failed jobs alone.
     *
     * @param  string  $fingerprint
     * @return void
     */
    public function delete($fingerprint)
    {
        $this->deleteGroups([$fingerprint]);
    }

    /**
     * Get the start of each ten minute bucket of the last day and the failures of each group in them.
     *
     * @param  array<int, string>  $fingerprints
     * @return array{labels: array<int, int>, counts: array<string, array<int, int>>}
     */
    public function sparklines(array $fingerprints)
    {
        $labels = $this->buckets();

        $results = array_values($this->pipeline(function ($pipe) use ($fingerprints, $labels) {
            foreach ($fingerprints as $fingerprint) {
                $pipe->hmget($this->key($fingerprint).':buckets', $labels);
            }
        }));

        $counts = [];

        foreach (array_values($fingerprints) as $index => $fingerprint) {
            $counts[$fingerprint] = array_map('intval', array_values((array) ($results[$index] ?? [])) ?: array_fill(0, count($labels), 0));
        }

        return ['labels' => $labels, 'counts' => $counts];
    }

    /**
     * Remove the jobs that failed before the failed job retention from their groups.
     *
     * Groups left without jobs are deleted, as are the sparkline buckets older than a day and the
     * least recently seen groups beyond the configured number of groups.
     *
     * @return void
     */
    public function trim()
    {
        $cutoff = CarbonImmutable::now()->getTimestamp() - $this->retention();

        // Groups not seen within the retention have no jobs left and their keys have expired...
        $this->deleteGroups($this->connection()->zrangebyscore('failure_groups', '-inf', '('.$cutoff) ?: []);

        $oldest = $this->oldestBucket($this->bucket());

        foreach (array_chunk($this->connection()->zrange('failure_groups', 0, -1) ?: [], 500) as $fingerprints) {
            $results = array_values($this->pipeline(function ($pipe) use ($fingerprints, $cutoff) {
                foreach ($fingerprints as $fingerprint) {
                    $pipe->zremrangebyscore($this->key($fingerprint).':jobs', '-inf', '('.$cutoff);
                    $pipe->zcard($this->key($fingerprint).':jobs');
                    $pipe->hkeys($this->key($fingerprint).':buckets');
                }
            }));

            $empty = $stale = [];

            foreach ($fingerprints as $index => $fingerprint) {
                if ((int) $results[$index * 3 + 1] === 0) {
                    $empty[] = $fingerprint;
                } elseif ($buckets = array_filter((array) $results[$index * 3 + 2], fn ($bucket) => (int) $bucket < $oldest)) {
                    $stale[$fingerprint] = array_values($buckets);
                }
            }

            $this->deleteGroups($empty);

            if ($stale) {
                $this->pipeline(function ($pipe) use ($stale) {
                    foreach ($stale as $fingerprint => $buckets) {
                        $pipe->hdel($this->key($fingerprint).':buckets', ...$buckets);
                    }
                });
            }
        }

        $this->dropBeyondLimit((int) $this->connection()->zcard('failure_groups'));
    }

    /**
     * Delete the least recently seen groups beyond the configured number of groups.
     *
     * @param  int  $count
     * @return void
     */
    protected function dropBeyondLimit($count)
    {
        $limit = (int) config('horizon.failure_groups.max_groups', 5000);

        if ($limit > 0 && $count > $limit) {
            $this->deleteGroups($this->connection()->zrange('failure_groups', 0, $count - $limit - 1) ?: []);
        }
    }

    /**
     * Delete the groups with the given fingerprints.
     *
     * @param  array<int, string>  $fingerprints
     * @return void
     */
    protected function deleteGroups(array $fingerprints)
    {
        if (empty($fingerprints)) {
            return;
        }

        $this->pipeline(function ($pipe) use ($fingerprints) {
            foreach ($fingerprints as $fingerprint) {
                foreach (['', ':jobs', ':queues', ':buckets'] as $suffix) {
                    $pipe->del($this->key($fingerprint).$suffix);
                }

                $pipe->zrem('failure_groups', $fingerprint);
                $pipe->zrem('failure_groups:count', $fingerprint);
                $pipe->zrem('failure_groups:resolved', $fingerprint);
            }
        });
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
            'resolved_at' => isset($attributes['resolved_at']) ? (int) $attributes['resolved_at'] : null,
            'regressed' => (bool) ($attributes['regressed'] ?? false),
            'regressed_at' => isset($attributes['regressed_at']) ? (int) $attributes['regressed_at'] : null,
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
     * Get the length of a sparkline bucket in seconds.
     *
     * @return int
     */
    protected function interval()
    {
        return static::BUCKET_LENGTH;
    }

    /**
     * Get the number of sparkline buckets kept.
     *
     * @return int
     */
    protected function bucketsKept()
    {
        return static::BUCKETS_KEPT;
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
     * Get the number of seconds the given group is kept for, counted from its last failure.
     *
     * @param  object  $group
     * @return int
     */
    protected function remainingRetention($group)
    {
        return max(1, $group->last_seen + $this->retention() - CarbonImmutable::now()->getTimestamp());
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
