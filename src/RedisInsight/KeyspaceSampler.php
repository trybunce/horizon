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
     * went through every key without reaching either limit.
     *
     * @return array{available: bool, unavailable: string|null, complete: bool, sampled_keys: int, sampled_bytes: int|null, duration_ms: float, families: array<int, array{family: string, label: string, keys: int, bytes: int|null}>}
     */
    public function sample()
    {
        $started = hrtime(true);

        $maxKeys = max(1, (int) config('horizon.redis_insight.max_keys', 2000));

        $deadline = $started + max(0, (int) config('horizon.redis_insight.time_budget_ms', 500)) * 1e6;

        $families = [];
        $seen = [];
        $complete = false;

        try {
            $client = new RedisClient($connection = $this->redis->connection('horizon'));

            $prefix = $client->prefix();
            $tags = array_map('strval', (array) $connection->smembers('monitoring'));
            $cursor = '0';

            do {
                [$cursor, $keys] = $client->scan($prefix, $cursor, addcslashes($prefix, '*?[]\\').'*', static::SCAN_COUNT);

                $keys = array_values(array_filter(array_unique($keys), fn ($key) => ! isset($seen[$key])));

                $kept = array_slice($keys, 0, $maxKeys - count($seen));

                foreach ($client->memoryUsage($kept, static::MEMORY_SAMPLES) as $key => $bytes) {
                    $seen[$key] = true;

                    if (! is_null($bytes)) {
                        $family = &$families[KeyFamilies::of(substr($key, strlen($prefix)), $tags)];
                        $family['keys'] = ($family['keys'] ?? 0) + 1;
                        $family['bytes'] = ($family['bytes'] ?? 0) + $bytes;
                        unset($family);
                    }
                }

                $complete = $cursor === '0' && count($kept) === count($keys);
            } while ($cursor !== '0' && count($seen) < $maxKeys && hrtime(true) < $deadline);
        } catch (Throwable $e) {
            return $this->unavailable(Failure::describe('SCAN', $e), $started);
        }

        return [
            'available' => true,
            'unavailable' => null,
            'complete' => $complete,
            'sampled_keys' => (int) array_sum(array_column($families, 'keys')),
            'sampled_bytes' => (int) array_sum(array_column($families, 'bytes')),
            'duration_ms' => $this->millisecondsSince($started),
            'families' => $this->families($families),
        ];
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
