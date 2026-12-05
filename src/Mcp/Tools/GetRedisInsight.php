<?php

namespace Laravel\Horizon\Mcp\Tools;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Horizon\Contracts\PayloadSizeRepository;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\PayloadSizes;
use Laravel\Horizon\RedisInsight\Report;
use Laravel\Horizon\RedisInsight\Sampler;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetRedisInsight extends Tool
{
    /**
     * The description of the tool.
     *
     * @var string
     */
    protected string $description = 'Get how Horizon uses Redis, from the latest sample: for each Redis server, the memory used against its maxmemory, the eviction policy with an assessment (allkeys-* may evict queued jobs, volatile-* the records of Horizon\'s jobs), fragmentation, evicted keys and clients; the families of Horizon\'s keys by bytes; the bytes waiting on each queue; and the payload sizes of the job classes with the largest payloads (bytes).';

    /**
     * Handle the tool request.
     *
     * @param  \Laravel\Mcp\Request  $request
     * @return \Laravel\Mcp\Response
     */
    public function handle(Request $request)
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 10);

        return $this->json([
            'redis' => $this->redis($limit),
            'payloads' => $this->payloads($limit),
        ]);
    }

    /**
     * Get the latest sample of the Redis servers.
     *
     * @param  int  $limit
     * @return array
     */
    protected function redis($limit)
    {
        if (! Sampler::enabled()) {
            return ['enabled' => false];
        }

        $latest = app(RedisInsightRepository::class)->latest();

        return [
            'enabled' => true,
            'sampled_at' => $this->time($latest['sampled_at'] ?? null),
            'interval_seconds' => Sampler::interval(),
            'connections' => array_map(function ($connection) {
                $connection = Report::connection($connection);

                return Arr::only($connection, ['name', 'horizon', 'cluster', 'nodes', 'redis_connections', 'queue_connections', 'available', 'unavailable', 'memory', 'policy']) + [
                    'fragmentation' => $connection['info']['mem_fragmentation_ratio'] ?? null,
                    'evicted_keys' => $connection['info']['evicted_keys'] ?? null,
                    'connected_clients' => $connection['info']['connected_clients'] ?? null,
                    'redis_version' => $connection['info']['redis_version'] ?? null,
                ];
            }, $latest['connections'] ?? []),
            'keyspace' => is_array($latest['keyspace'] ?? null)
                ? Arr::except($latest['keyspace'], ['duration_ms'])
                : null,
            'queues' => array_slice($latest['queues'] ?? [], 0, $limit),
        ];
    }

    /**
     * Get the payload sizes of the job classes with the largest payloads over the trends window.
     *
     * @param  int  $limit
     * @return array
     */
    protected function payloads($limit)
    {
        if (! PayloadSizes::enabled()) {
            return ['enabled' => false];
        }

        $sizes = app(PayloadSizeRepository::class);

        $window = (int) round(max((float) config('horizon.trends.retention', 24), 0) * 3600);

        return [
            'enabled' => true,
            'window_hours' => $window / 3600,
            'sample_rate' => PayloadSizes::sampleRate(),
            'warn_bytes' => PayloadSizes::warnBytes(),
            'classes' => array_keys(PayloadSizes::CLASSES),
            'jobs' => array_slice($sizes->sizes()['jobs'], 0, $limit),
            'large_payloads' => count($sizes->largePayloads(CarbonImmutable::now()->getTimestamp() - $window)),
        ];
    }

    /**
     * Get the tool's input schema.
     *
     * @param  \Illuminate\Contracts\JsonSchema\JsonSchema  $schema
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->description('The most queues and job classes to list, 10 by default.'),
        ];
    }
}
