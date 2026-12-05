<?php

namespace Laravel\Horizon\RedisInsight;

class Report
{
    /**
     * Add the memory used against the limit and the assessment of the eviction policy to a sampled server.
     *
     * A memory limit of zero means Redis has none, so the limit and the share used are null.
     *
     * @param  array  $connection
     * @return array
     */
    public static function connection(array $connection)
    {
        $info = is_array($connection['info'] ?? null) ? $connection['info'] : [];

        $used = $info['used_memory'] ?? null;
        $limit = isset($info['maxmemory']) && $info['maxmemory'] > 0 ? (int) $info['maxmemory'] : null;

        return $connection + [
            'memory' => [
                'used' => $used,
                'peak' => $info['used_memory_peak'] ?? null,
                'limit' => $limit,
                'ratio' => ! is_null($used) && ! is_null($limit) ? round($used / $limit, 4) : null,
            ],
            'policy' => ($connection['available'] ?? false)
                ? EvictionPolicy::assess($info['maxmemory_policy'] ?? null, $info['maxmemory'] ?? null)
                : null,
        ];
    }
}
