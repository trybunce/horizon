<?php

namespace Laravel\Horizon\Tests\Feature;

use Laravel\Horizon\Contracts\ExportsMeasurements;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\Tests\IntegrationTest;

class PrometheusRedisInsightTest extends IntegrationTest
{
    public function test_the_memory_and_evictions_of_each_redis_server_are_exported()
    {
        resolve(RedisInsightRepository::class)->record(['sampled_at' => 1700000000, 'connections' => [
            ['name' => 'queues', 'available' => true, 'info' => ['used_memory' => 2048, 'maxmemory' => 0, 'evicted_keys' => 0]],
            ['name' => 'horizon', 'available' => true, 'info' => ['used_memory' => 1024, 'maxmemory' => 4096, 'evicted_keys' => 12]],
            ['name' => 'down', 'available' => false, 'unavailable' => 'INFO failed (NOPERM)', 'info' => null],
        ]]);

        $this->assertStringContainsString(<<<'PROMETHEUS'
# HELP horizon_redis_used_memory_bytes Memory used by the Redis server.
# TYPE horizon_redis_used_memory_bytes gauge
horizon_redis_used_memory_bytes{connection="horizon"} 1024
horizon_redis_used_memory_bytes{connection="queues"} 2048
# HELP horizon_redis_maxmemory_bytes Memory limit of the Redis server, 0 when it has none.
# TYPE horizon_redis_maxmemory_bytes gauge
horizon_redis_maxmemory_bytes{connection="horizon"} 4096
horizon_redis_maxmemory_bytes{connection="queues"} 0
# HELP horizon_redis_evicted_keys_total Keys the Redis server evicted since it started.
# TYPE horizon_redis_evicted_keys_total counter
horizon_redis_evicted_keys_total{connection="horizon"} 12
horizon_redis_evicted_keys_total{connection="queues"} 0
# HELP horizon_scrape_duration_seconds
PROMETHEUS, $this->export());
    }

    public function test_nothing_is_exported_without_a_sample_or_when_redis_insight_is_off()
    {
        $this->assertStringNotContainsString('horizon_redis_', $this->export());

        resolve(RedisInsightRepository::class)->record(['sampled_at' => 1700000000, 'connections' => [
            ['name' => 'horizon', 'available' => true, 'info' => ['used_memory' => 1024, 'maxmemory' => 4096, 'evicted_keys' => 12]],
        ]]);

        config(['horizon.redis_insight.enabled' => false]);

        $this->assertStringNotContainsString('horizon_redis_', $this->export());
    }

    /**
     * Get the current export.
     *
     * @return string
     */
    protected function export()
    {
        return resolve(ExportsMeasurements::class)->export();
    }
}
