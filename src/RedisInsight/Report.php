<?php

namespace Laravel\Horizon\RedisInsight;

class Report
{
    /**
     * Add the memory used against the limit and the assessment of the eviction policy to a sampled server.
     *
     * A memory limit of zero means Redis has none, so the limit and the share used are null. For a
     * cluster, the node using the largest share of its own limit is reported too.
     *
     * @param  array  $connection
     * @return array
     */
    public static function connection(array $connection)
    {
        $info = is_array($connection['info'] ?? null) ? $connection['info'] : [];

        $used = $info['used_memory'] ?? null;
        $limit = isset($info['maxmemory']) && $info['maxmemory'] > 0 ? (int) $info['maxmemory'] : null;

        $fullest = collect($connection['node_memory'] ?? [])
            ->filter(fn ($node) => ($node['maxmemory'] ?? 0) > 0 && ! is_null($node['used_memory'] ?? null))
            ->map(fn ($node) => ['used' => (int) $node['used_memory'], 'limit' => (int) $node['maxmemory'], 'ratio' => round($node['used_memory'] / $node['maxmemory'], 4)])
            ->sortByDesc('ratio')
            ->first();

        return $connection + [
            'memory' => [
                'used' => $used,
                'peak' => $info['used_memory_peak'] ?? null,
                'limit' => $limit,
                'ratio' => ! is_null($used) && ! is_null($limit) ? round($used / $limit, 4) : null,
                'fullest_node' => $fullest,
            ],
            'policy' => ($connection['available'] ?? false)
                ? EvictionPolicy::assess($info['maxmemory_policy'] ?? null, $info['maxmemory'] ?? null)
                : null,
        ];
    }
}
