<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\PhpRedisClusterConnection;
use Illuminate\Redis\Connections\PredisClusterConnection;
use Laravel\Horizon\RedisInsight\KeyspaceSampler;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;
use Predis\Client as PredisClient;
use Predis\Cluster\RedisStrategy;
use Predis\Configuration\Options;
use Predis\Connection\Cluster\RedisCluster as PredisRedisCluster;
use Predis\Connection\NodeConnectionInterface;

class ClusterKeyspaceSampleTest extends IntegrationTest
{
    public function test_a_phpredis_cluster_is_scanned_on_the_node_of_horizons_prefix_and_each_key_is_measured_on_its_node()
    {
        if (! class_exists(\RedisCluster::class)) {
            $this->markTestSkipped('The redis extension is required.');
        }

        $job = '{horizon:}3b5e9f9c-7c1a-4f1e-9a43-0c4f4e8d2b1a';

        $client = Mockery::mock(\RedisCluster::class);
        $client->shouldReceive('getOption')->with(\Redis::OPT_PREFIX)->andReturn('{horizon:}');
        $client->shouldReceive('smembers')->with('monitoring')->andReturn([]);
        $client->shouldReceive('clearLastError')->andReturn(true);
        $client->shouldReceive('getLastError')->andReturn(null);
        $client->shouldReceive('rawCommand')->with('{horizon:}', 'SCAN', '0', 'MATCH', '{horizon:}*', 'COUNT', '500')->andReturn(['7', [$job]]);
        $client->shouldReceive('rawCommand')->with('{horizon:}', 'SCAN', '7', 'MATCH', '{horizon:}*', 'COUNT', '500')->andReturn(['0', ['{horizon:}recent_jobs']]);
        $client->shouldReceive('rawCommand')->with($job, 'MEMORY', 'USAGE', $job, 'SAMPLES', '5')->andReturn(300);
        $client->shouldReceive('rawCommand')->with('{horizon:}recent_jobs', 'MEMORY', 'USAGE', '{horizon:}recent_jobs', 'SAMPLES', '5')->andReturn(100);

        $redis = Mockery::mock(RedisFactory::class);
        $redis->shouldReceive('connection')->with('horizon')->andReturn(new PhpRedisClusterConnection($client));

        $sample = (new KeyspaceSampler($redis))->sample();

        $this->assertTrue($sample['complete']);
        $this->assertSame([2, 400], [$sample['sampled_keys'], $sample['sampled_bytes']]);
        $this->assertSame([['jobs', 1, 300], ['job_lists', 1, 100]], array_map(
            fn ($family) => [$family['family'], $family['keys'], $family['bytes']], $sample['families']
        ));
    }

    public function test_a_predis_cluster_is_scanned_and_measured_on_the_node_holding_each_slot()
    {
        $job = '{horizon:}3b5e9f9c-7c1a-4f1e-9a43-0c4f4e8d2b1a';

        $strategy = new RedisStrategy;
        $slot = $strategy->getSlotByKey('{horizon:}');

        $node = Mockery::mock(NodeConnectionInterface::class);
        $node->shouldReceive('executeCommand')->andReturnUsing(fn ($command) => match ([$command->getId(), ...$command->getArguments()]) {
            ['SCAN', '0', 'MATCH', '{horizon:}*', 'COUNT', '500'] => ['0', [$job, '{horizon:}recent_jobs']],
            ['MEMORY', 'USAGE', $job, 'SAMPLES', '5'] => 300,
            ['MEMORY', 'USAGE', '{horizon:}recent_jobs', 'SAMPLES', '5'] => 100,
        });

        $cluster = Mockery::mock(PredisRedisCluster::class);
        $cluster->shouldReceive('getClusterStrategy')->andReturn($strategy);
        $cluster->shouldReceive('getConnectionBySlot')->with($slot)->andReturn($node);

        $client = Mockery::mock(PredisClient::class);
        $client->shouldReceive('getConnection')->andReturn($cluster);
        $client->shouldReceive('getOptions')->andReturn(new Options(['prefix' => '{horizon:}']));
        $client->shouldReceive('smembers')->with('monitoring')->andReturn([]);

        $redis = Mockery::mock(RedisFactory::class);
        $redis->shouldReceive('connection')->with('horizon')->andReturn(new PredisClusterConnection($client));

        $sample = (new KeyspaceSampler($redis))->sample();

        $this->assertTrue($sample['complete']);
        $this->assertSame([2, 400], [$sample['sampled_keys'], $sample['sampled_bytes']]);
    }
}
