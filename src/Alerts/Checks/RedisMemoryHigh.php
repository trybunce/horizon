<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\PayloadSizes;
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
     * Servers without a memory limit are left out, as are servers whose INFO could not be read.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $threshold = $this->setting('threshold', 85);

        return collect(app(RedisInsightRepository::class)->latest()['connections'] ?? [])
            ->filter(fn ($connection) => ($connection['available'] ?? false)
                && ($connection['info']['maxmemory'] ?? 0) > 0
                && ! is_null($connection['info']['used_memory'] ?? null))
            ->map(function ($connection) {
                return $connection + ['percent' => round($connection['info']['used_memory'] / $connection['info']['maxmemory'] * 100, 1)];
            })
            ->filter(fn ($connection) => $connection['percent'] >= $threshold)
            ->map(fn ($connection) => $this->alert(
                $connection['name'], "Redis {$connection['name']} is {$connection['percent']}% full",
                "The Redis server of the [{$connection['name']}] connection uses ".PayloadSizes::readable($connection['info']['used_memory'])
                    .' of its '.PayloadSizes::readable($connection['info']['maxmemory'])." maxmemory ({$connection['percent']}%). With the "
                    .($connection['info']['maxmemory_policy'] ?? 'unknown').' eviction policy, it '
                    .(($connection['info']['maxmemory_policy'] ?? null) === 'noeviction' ? 'refuses writes, such as pushed jobs, once it is full.' : 'evicts keys once it is full.'),
                [
                    'connection' => $connection['name'],
                    'used_memory' => $connection['info']['used_memory'],
                    'maxmemory' => $connection['info']['maxmemory'],
                    'percent' => $connection['percent'],
                    'policy' => $connection['info']['maxmemory_policy'] ?? null,
                    'threshold' => $threshold,
                ],
                $this->dashboardUrl('redis')
            ))
            ->values()
            ->all();
    }
}
