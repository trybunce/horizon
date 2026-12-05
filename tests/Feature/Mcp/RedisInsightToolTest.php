<?php

namespace Laravel\Horizon\Tests\Feature\Mcp;

use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\Mcp\HorizonServer;
use Laravel\Horizon\Mcp\Tools\GetRedisInsight;
use Laravel\Horizon\RedisInsight\Sampler;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\JobWithArguments;

class RedisInsightToolTest extends McpTestCase
{
    public function test_the_redis_servers_and_payload_sizes_are_reported()
    {
        config(['horizon.payloads.warn_bytes' => 2000]);

        Queue::push(new BasicJob);
        Queue::push(new JobWithArguments(str_repeat('a', 3000), 1, 'secret'));

        resolve(RedisInsightRepository::class)->record([
            'sampled_at' => 1700000000,
            'connections' => [
                ['name' => 'horizon', 'horizon' => true, 'cluster' => false, 'nodes' => 1, 'redis_connections' => ['default'], 'queue_connections' => ['redis'], 'available' => true, 'unavailable' => null, 'info' => [
                    'used_memory' => 900, 'used_memory_peak' => 950, 'maxmemory' => 1000, 'maxmemory_policy' => 'volatile-lru',
                    'mem_fragmentation_ratio' => 1.2, 'evicted_keys' => 3, 'expired_keys' => 9, 'connected_clients' => 4, 'redis_version' => '7.2.5',
                ]],
            ],
            'keyspace' => ['available' => true, 'complete' => true, 'sampled_keys' => 2, 'sampled_bytes' => 200, 'duration_ms' => 1.5, 'families' => [['family' => 'jobs', 'label' => 'Job records', 'keys' => 2, 'bytes' => 200]]],
            'queues' => [['connection' => 'redis', 'queue' => 'default', 'available' => true, 'bytes' => 120]],
        ]);

        $data = HorizonServer::tool(GetRedisInsight::class, ['limit' => 1])->data();

        $connection = $data['redis']['connections'][0];

        $this->assertSame(['ratio' => 0.9, 'limit' => 1000], ['ratio' => $connection['memory']['ratio'], 'limit' => $connection['memory']['limit']]);
        $this->assertSame(['warning', 'volatile-lru'], [$connection['policy']['level'], $connection['policy']['policy']]);
        $this->assertSame([1.2, 3, 4, '7.2.5'], [$connection['fragmentation'], $connection['evicted_keys'], $connection['connected_clients'], $connection['redis_version']]);
        $this->assertArrayNotHasKey('info', $connection);
        $this->assertSame(300, $data['redis']['interval_seconds']);
        $this->assertSame('jobs', $data['redis']['keyspace']['families'][0]['family']);
        $this->assertArrayNotHasKey('duration_ms', $data['redis']['keyspace']);
        $this->assertSame(120, $data['redis']['queues'][0]['bytes']);

        $this->assertSame([JobWithArguments::class], array_column($data['payloads']['jobs'], 'name'));
        $this->assertSame(1, $data['payloads']['jobs'][0]['large']);
        $this->assertSame(1, $data['payloads']['large_payloads']);
        $this->assertSame(2000, $data['payloads']['warn_bytes']);
    }

    public function test_a_real_sample_is_reported()
    {
        resolve(Sampler::class)->sample();

        $data = HorizonServer::tool(GetRedisInsight::class)->data();

        $this->assertSame('horizon', $data['redis']['connections'][0]['name']);
        $this->assertGreaterThan(0, $data['redis']['connections'][0]['memory']['used']);
        $this->assertTrue($data['redis']['keyspace']['available']);
    }

    public function test_switched_off_parts_are_reported_as_disabled()
    {
        config(['horizon.redis_insight.enabled' => false, 'horizon.payloads.enabled' => false]);

        $data = HorizonServer::tool(GetRedisInsight::class)->data();

        $this->assertSame(['redis' => ['enabled' => false], 'payloads' => ['enabled' => false]], $data);
    }
}
