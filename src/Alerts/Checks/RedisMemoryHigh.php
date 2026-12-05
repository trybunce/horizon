<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\PayloadSizes;
use Laravel\Horizon\RedisInsight\Report;
use Laravel\Horizon\RedisInsight\Sampler;

class RedisMemoryHigh extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'redis_memory_high';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['for' => 300, 'threshold' => 85];
    }

    /**
     * Get why the check can not run, if it can not.
     *
     * @return string|null
     */
    public function unavailable()
    {
        return Sampler::enabled()
            ? null
            : 'Redis insight is off (horizon.redis_insight.enabled), so the memory of the Redis servers is not sampled.';
    }

    /**
     * Fire for each Redis server that uses the threshold's percentage of its memory limit or more.
     *
     * A cluster fires when one of its nodes does, as a full node refuses or evicts the keys of its
     * slots while the others have room. Servers and nodes without a memory limit are left out,
     * as are servers whose INFO could not be read.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $threshold = $this->setting('threshold', 85);

        return collect(app(RedisInsightRepository::class)->latest()['connections'] ?? [])
            ->filter(fn ($connection) => $connection['available'] ?? false)
            ->map(fn ($connection) => Report::connection($connection))
            ->map(fn ($connection) => [$connection, $connection['memory']['fullest_node'] ?? $connection['memory']])
            ->filter(fn ($pair) => ! is_null($pair[1]['ratio'] ?? null) && $pair[1]['ratio'] * 100 >= $threshold)
            ->map(function ($pair) use ($threshold) {
                [$connection, $memory] = $pair;

                $percent = round($memory['ratio'] * 100, 1);
                $node = ! is_null($connection['memory']['fullest_node']);
                $policy = $connection['info']['maxmemory_policy'] ?? null;

                return $this->alert(
                    $connection['name'], "Redis {$connection['name']} is {$percent}% full",
                    ($node ? "The fullest node of the Redis cluster of the [{$connection['name']}] connection uses " : "The Redis server of the [{$connection['name']}] connection uses ")
                        .PayloadSizes::readable($memory['used']).' of its '.PayloadSizes::readable($memory['limit'])." maxmemory ({$percent}%). With the "
                        .($policy ?? 'unknown').' eviction policy, it '
                        .($policy === 'noeviction' ? 'refuses writes, such as pushed jobs, once it is full.' : 'evicts keys once it is full.'),
                    [
                        'connection' => $connection['name'],
                        'used_memory' => $memory['used'],
                        'maxmemory' => $memory['limit'],
                        'percent' => $percent,
                        'policy' => $policy,
                        'threshold' => $threshold,
                        'fullest_node' => $node,
                    ],
                    $this->dashboardUrl('redis')
                );
            })
            ->values()
            ->all();
    }
}
