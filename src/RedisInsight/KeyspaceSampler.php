<?php

namespace Laravel\Horizon\RedisInsight;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Throwable;

class KeyspaceSampler
{
    /**
     * The number of keys each SCAN call looks at.
     *
     * @var int
     */
    const SCAN_COUNT = 500;

    /**
     * The number of nested values MEMORY USAGE looks at to estimate a key's size.
     *
     * @var int
     */
    const MEMORY_SAMPLES = 5;

    /**
     * The Redis factory implementation.
     *
     * @var \Illuminate\Contracts\Redis\Factory
     */
    public $redis;

    /**
     * Create a new sampler instance.
     *
     * @param  \Illuminate\Contracts\Redis\Factory  $redis
     * @return void
     */
    public function __construct(RedisFactory $redis)
    {
        $this->redis = $redis;
    }

    /**
     * Sample the keys under Horizon's prefix and the bytes they take, by family.
     *
     * The keys are scanned up to the configured number of keys, or until the time budget is
     * spent, which is checked after each batch of keys. The sample is complete when the scan
     * went through every key without reaching either limit. When the server does not answer
     * MEMORY USAGE, the keys are still counted, without their bytes.
     *
     * @return array{available: bool, unavailable: string|null, sizes_unavailable: string|null, complete: bool, sampled_keys: int, sampled_bytes: int|null, duration_ms: float, families: array<int, array{family: string, label: string, keys: int, bytes: int|null}>}
     */
    public function sample()
    {
        $started = hrtime(true);

        $maxKeys = max(1, (int) config('horizon.redis_insight.max_keys', 2000));

        $deadline = $started + max(0, (int) config('horizon.redis_insight.time_budget_ms', 500)) * 1e6;

        $families = [];
        $seen = [];
        $complete = false;
        $sizesUnavailable = null;

        try {
            $client = $this->client($connection = $this->redis->connection('horizon'));

            $prefix = $client->prefix();
            $tags = array_map('strval', (array) $connection->smembers('monitoring'));
            $cursor = '0';

            do {
                [$cursor, $keys] = $client->scan($prefix, $cursor, addcslashes($prefix, '*?[]\\').'*', static::SCAN_COUNT);

                $keys = array_values(array_filter(array_unique($keys), fn ($key) => ! isset($seen[$key])));

                $kept = array_slice($keys, 0, $maxKeys - count($seen));

                if (is_null($sizesUnavailable)) {
                    try {
                        $sizes = $client->memoryUsage($kept, static::MEMORY_SAMPLES);
                    } catch (Throwable $e) {
                        $sizesUnavailable = Failure::describe('MEMORY USAGE', $e);
                    }
                }

                foreach (is_null($sizesUnavailable) ? $sizes : array_fill_keys($kept, false) as $key => $bytes) {
                    $seen[$key] = true;

                    // A key that expired since it was scanned is left out...
                    if (! is_null($bytes)) {
                        $family = &$families[KeyFamilies::of(substr($key, strlen($prefix)), $tags)];
                        $family['keys'] = ($family['keys'] ?? 0) + 1;
                        $family['bytes'] = is_int($bytes) ? ($family['bytes'] ?? 0) + $bytes : null;
                        unset($family);
                    }
                }

                $complete = $cursor === '0' && count($kept) === count($keys);
            } while ($cursor !== '0' && count($seen) < $maxKeys && hrtime(true) < $deadline);
        } catch (Throwable $e) {
            return $this->unavailable(Failure::describe('SCAN', $e), $started);
        }

        if (! is_null($sizesUnavailable)) {
            $families = array_map(fn ($family) => ['keys' => $family['keys'], 'bytes' => null], $families);
        }

        return [
            'available' => true,
            'unavailable' => null,
            'sizes_unavailable' => $sizesUnavailable,
            'complete' => $complete,
            'sampled_keys' => (int) array_sum(array_column($families, 'keys')),
            'sampled_bytes' => is_null($sizesUnavailable) ? (int) array_sum(array_column($families, 'bytes')) : null,
            'duration_ms' => $this->millisecondsSince($started),
            'families' => $this->families($families),
        ];
    }

    /**
     * Get a client for the given Redis connection.
     *
     * @param  \Illuminate\Redis\Connections\Connection  $connection
     * @return \Laravel\Horizon\RedisInsight\RedisClient
     */
    protected function client($connection)
    {
        return new RedisClient($connection);
    }

    /**
     * List the given families, the largest first.
     *
     * @param  array<string, array{keys: int, bytes: int|null}>  $families
     * @return array<int, array{family: string, label: string, keys: int, bytes: int|null}>
     */
    protected function families(array $families)
    {
        return collect($families)
            ->map(fn ($family, $name) => [
                'family' => $name, 'label' => KeyFamilies::FAMILIES[$name] ?? $name, 'keys' => $family['keys'], 'bytes' => $family['bytes'],
            ])
            ->sortBy([['bytes', 'desc'], ['keys', 'desc'], ['family', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Get the result of a keyspace sample that could not be taken.
     *
     * @param  string  $reason
     * @param  int  $started
     * @return array
     */
    protected function unavailable($reason, $started)
    {
        return [
            'available' => false,
            'unavailable' => $reason,
            'sizes_unavailable' => null,
            'complete' => false,
            'sampled_keys' => 0,
            'sampled_bytes' => null,
            'duration_ms' => $this->millisecondsSince($started),
            'families' => [],
        ];
    }

    /**
     * Get the milliseconds since the given high resolution time.
     *
     * @param  int  $started
     * @return float
     */
    protected function millisecondsSince($started)
    {
        return round((hrtime(true) - $started) / 1e6, 1);
    }
}
