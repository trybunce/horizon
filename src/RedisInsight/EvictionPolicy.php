<?php

namespace Laravel\Horizon\RedisInsight;

class EvictionPolicy
{
    /**
     * Assess how safe the given eviction policy is for Horizon.
     *
     * An allkeys-* policy may evict the lists that hold queued jobs, which are then lost (critical).
     * A volatile-* policy may evict keys with a TTL, such as Horizon's job records (warning). With
     * noeviction, Redis refuses writes when it is full instead of dropping data (ok).
     *
     * @param  string|null  $policy
     * @param  int|null  $maxmemory
     * @return array{level: string, policy: string|null, explanation: string}
     */
    public static function assess($policy, $maxmemory = null)
    {
        $policy = is_string($policy) && $policy !== '' ? strtolower($policy) : null;

        [$level, $explanation] = match (true) {
            is_null($policy) => ['unknown', 'The eviction policy could not be read.'],
            str_starts_with($policy, 'allkeys-') => ['critical', 'When memory runs out, Redis may evict any key, including the lists that hold queued jobs. Those jobs are lost without failing.'],
            str_starts_with($policy, 'volatile-') => ['warning', 'When memory runs out, Redis may evict keys that expire, such as the records of Horizon\'s jobs. Queued jobs stay, but jobs may vanish from the dashboard.'],
            $policy === 'noeviction' => ['ok', 'When memory runs out, Redis refuses new writes instead of evicting keys, so pushes fail loudly and no job is lost silently.'],
            default => ['unknown', 'Horizon does not know this eviction policy.'],
        };

        if ($maxmemory === 0 && $level !== 'unknown') {
            $explanation .= ' No memory limit is set, so nothing is evicted until one is.';
        }

        return ['level' => $level, 'policy' => $policy, 'explanation' => $explanation];
    }
}
