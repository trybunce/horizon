<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\RedisInsight\EvictionPolicy;
use Laravel\Horizon\RedisInsight\Sampler;

class RedisEvictionPolicy extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'redis_eviction_policy';
    }

    /**
     * Get the severity of the check's alerts when the configuration does not set one.
     *
     * @return string
     */
    public function defaultSeverity()
    {
        return 'critical';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['cooldown' => 86400];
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
            : 'Redis insight is off (horizon.redis_insight.enabled), so the eviction policies of the Redis servers are not read.';
    }

    /**
     * Fire for each Redis server whose eviction policy may evict Horizon's data.
     *
     * The severity follows the policy rather than the settings: an allkeys-* policy may evict
     * queued jobs (critical), a volatile-* policy the records of Horizon's jobs (warning).
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        return collect(app(RedisInsightRepository::class)->latest()['connections'] ?? [])
            ->filter(fn ($connection) => $connection['available'] ?? false)
            ->map(fn ($connection) => [$connection, EvictionPolicy::assess($connection['info']['maxmemory_policy'] ?? null, $connection['info']['maxmemory'] ?? null)])
            ->filter(fn ($pair) => in_array($pair[1]['level'], ['critical', 'warning'], true))
            ->map(function ($pair) {
                [$connection, $assessment] = $pair;

                $alert = $this->alert(
                    $connection['name'], "Redis {$connection['name']} may evict Horizon's data",
                    "The Redis server of the [{$connection['name']}] connection uses the {$assessment['policy']} eviction policy. {$assessment['explanation']} Use noeviction for the queues and Horizon's data.",
                    ['connection' => $connection['name'], 'policy' => $assessment['policy'], 'maxmemory' => $connection['info']['maxmemory'] ?? null],
                    $this->dashboardUrl('redis')
                );

                $alert->severity = $assessment['level'];

                return $alert;
            })
            ->values()
            ->all();
    }
}
