<?php

namespace Laravel\Horizon\Tests\Feature;

use ArrayIterator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Redis\Connections\PhpRedisClusterConnection;
use Illuminate\Redis\Connections\PredisClusterConnection;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Listeners\SampleRedisInsight;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\RedisInsight\Connections;
use Laravel\Horizon\RedisInsight\RedisInfo;
use Laravel\Horizon\RedisInsight\Sampler;
use Laravel\Horizon\Tests\Feature\Concerns\SwitchesRedisClients;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class RedisInsightSamplingTest extends IntegrationTest
{
    use SwitchesRedisClients;

    /**
     * The time the tests are frozen at.
     */
    const NOW = 1700000100;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::NOW));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    #[DataProvider('redisClients')]
    public function test_the_info_of_each_server_is_sampled($client)
    {
        $this->useRedisClient($client);

        $this->assertNull(resolve(RedisInsightRepository::class)->latest());

        resolve(Sampler::class)->sample();

        $snapshot = resolve(RedisInsightRepository::class)->latest();

        $this->assertSame(static::NOW, $snapshot['sampled_at']);
        $this->assertCount(1, $snapshot['connections']);

        $connection = $snapshot['connections'][0];

        $this->assertSame(['horizon', true, false, true, null, 1], [
            $connection['name'], $connection['horizon'], $connection['cluster'], $connection['available'], $connection['unavailable'], $connection['nodes'],
        ]);
        $this->assertSame(array_keys(RedisInfo::FIELDS), array_keys($connection['info']));
        $this->assertGreaterThan(0, $connection['info']['used_memory']);
        $this->assertIsInt($connection['info']['maxmemory']);
        $this->assertIsString($connection['info']['maxmemory_policy']);
        $this->assertMatchesRegularExpression('/^\d+\.\d+/', $connection['info']['redis_version']);
        $this->assertGreaterThanOrEqual(1, $connection['info']['connected_clients']);
    }

    #[DataProvider('redisClients')]
    #[DefineEnvironment('queuesOnUnreachableServer')]
    public function test_a_server_that_can_not_be_reached_is_unavailable($client)
    {
        $this->useRedisClient($client);

        resolve(Sampler::class)->sample();

        $connections = resolve(RedisInsightRepository::class)->latest()['connections'];

        $this->assertSame(['horizon', 'down'], array_column($connections, 'name'));
        $this->assertTrue($connections[0]['available']);
        $this->assertSame([false, null, null], [$connections[1]['available'], $connections[1]['info'], $connections[1]['nodes']]);
        $this->assertMatchesRegularExpression('/^INFO failed \(\w+\)$/', $connections[1]['unavailable']);
        $this->assertStringNotContainsString('127.0.0.1', json_encode($connections));
    }

    public function test_a_server_that_refuses_info_is_unavailable_with_the_error_code()
    {
        $connection = Mockery::mock();
        $connection->shouldReceive('client')->andReturn(null);
        $connection->shouldReceive('info')->andThrow(new RuntimeException("NOPERM User default has no permissions to run the 'info' command"));

        $redis = Mockery::mock(RedisFactory::class);
        $redis->shouldReceive('connection')->with('horizon')->andReturn($connection);

        (new Sampler($redis, new Connections, resolve(RedisInsightRepository::class)))->sample();

        $this->assertSame('INFO failed (NOPERM)', resolve(RedisInsightRepository::class)->latest()['connections'][0]['unavailable']);
    }

    public function test_a_server_that_answers_info_with_nothing_is_unavailable()
    {
        $connection = Mockery::mock();
        $connection->shouldReceive('client')->andReturn(null);
        $connection->shouldReceive('info')->andReturn(false);

        $redis = Mockery::mock(RedisFactory::class);
        $redis->shouldReceive('connection')->with('horizon')->andReturn($connection);

        (new Sampler($redis, new Connections, resolve(RedisInsightRepository::class)))->sample();

        $this->assertSame('INFO returned nothing', resolve(RedisInsightRepository::class)->latest()['connections'][0]['unavailable']);
    }

    public function test_each_master_of_a_phpredis_cluster_is_sampled()
    {
        if (! class_exists(\RedisCluster::class)) {
            $this->markTestSkipped('The redis extension is required.');
        }

        $client = Mockery::mock(\RedisCluster::class);
        $client->shouldReceive('_masters')->andReturn([['10.0.0.1', 7000], ['10.0.0.2', 7001]]);
        $client->shouldReceive('info')->with(['10.0.0.1', 7000])->andReturn(['used_memory' => 100, 'maxmemory' => 1000, 'maxmemory_policy' => 'noeviction', 'evicted_keys' => 1]);
        $client->shouldReceive('info')->with(['10.0.0.2', 7001])->andReturn(['used_memory' => 200, 'maxmemory' => 1000, 'maxmemory_policy' => 'volatile-ttl', 'evicted_keys' => 2]);

        $connection = $this->sampleWith(new PhpRedisClusterConnection($client));

        $this->assertSame(2, $connection['nodes']);
        $this->assertSame([['used_memory' => 100, 'maxmemory' => 1000], ['used_memory' => 200, 'maxmemory' => 1000]], $connection['node_memory']);
        $this->assertSame([300, 2000, 'volatile-ttl', 3], [
            $connection['info']['used_memory'], $connection['info']['maxmemory'], $connection['info']['maxmemory_policy'], $connection['info']['evicted_keys'],
        ]);
        $this->assertStringNotContainsString('10.0.0', json_encode($connection));
    }

    public function test_each_node_of_a_predis_cluster_is_sampled()
    {
        $nodes = collect([100, 250])->mapWithKeys(function ($memory, $index) {
            $node = Mockery::mock();
            $node->shouldReceive('info')->andReturn(['Memory' => ['used_memory' => (string) $memory, 'maxmemory' => '0']]);

            return ['10.0.0.'.$index.':7000' => $node];
        });

        $client = Mockery::mock(\Predis\Client::class);
        $client->shouldReceive('getIterator')->andReturn(new ArrayIterator($nodes->all()));

        $connection = $this->sampleWith(new PredisClusterConnection($client));

        $this->assertSame([2, 350, 0], [$connection['nodes'], $connection['info']['used_memory'], $connection['info']['maxmemory']]);
    }

    public function test_the_sample_holds_no_paths_or_hosts()
    {
        resolve(Sampler::class)->sample();

        $stored = Redis::connection('horizon')->get('redis_insight:latest');

        foreach (['config_file', 'executable', '"os"', 'run_id', 'tcp_port', '127.0.0.1', 'localhost'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    public function test_one_master_samples_per_interval()
    {
        $first = new SampleRedisInsight;
        $second = new SampleRedisInsight;

        $first->handle($this->looped());
        $this->assertSame(static::NOW, resolve(RedisInsightRepository::class)->latest()['sampled_at']);
        $this->assertEqualsWithDelta(300, Redis::connection('horizon')->ttl('redis_insight:sampling'), 5);

        // Another master finds the lock taken by the first...
        $this->travelTo(CarbonImmutable::createFromTimestamp(static::NOW + 10));
        $second->handle($this->looped());
        $this->assertSame(static::NOW, resolve(RedisInsightRepository::class)->latest()['sampled_at']);

        // Once the lock expired, the next master to try samples, at most once a minute...
        Redis::connection('horizon')->del('redis_insight:sampling');

        $this->travelTo(CarbonImmutable::createFromTimestamp(static::NOW + 60));
        $second->handle($this->looped());
        $this->assertSame(static::NOW, resolve(RedisInsightRepository::class)->latest()['sampled_at']);

        $this->travelTo(CarbonImmutable::createFromTimestamp(static::NOW + 70));
        $second->handle($this->looped());
        $this->assertSame(static::NOW + 70, resolve(RedisInsightRepository::class)->latest()['sampled_at']);
    }

    public function test_the_master_loop_samples_the_redis_servers()
    {
        config(['horizon.redis_insight.interval' => 120]);

        event($this->looped());

        $this->assertSame(static::NOW, resolve(RedisInsightRepository::class)->latest()['sampled_at']);
        $this->assertEqualsWithDelta(120, Redis::connection('horizon')->ttl('redis_insight:sampling'), 5);
    }

    public function test_nothing_is_sampled_when_disabled()
    {
        config(['horizon.redis_insight.enabled' => false]);

        (new SampleRedisInsight)->handle($this->looped());

        $this->assertNull(resolve(RedisInsightRepository::class)->latest());
        $this->assertSame(0, Redis::connection('horizon')->exists('redis_insight:sampling'));
    }

    public function test_the_latest_sample_is_kept_for_the_trends_retention()
    {
        config(['horizon.trends' => ['interval' => 15, 'retention' => 2]]);

        resolve(Sampler::class)->sample();

        $this->assertEqualsWithDelta(7200, Redis::connection('horizon')->ttl('redis_insight:latest'), 5);
    }

    /**
     * Sample the "horizon" connection through the given connection and get its sample.
     *
     * @param  \Illuminate\Redis\Connections\Connection  $connection
     * @return array
     */
    protected function sampleWith($connection)
    {
        $redis = Mockery::mock(RedisFactory::class);
        $redis->shouldReceive('connection')->with('horizon')->andReturn($connection);

        (new Sampler($redis, new Connections, resolve(RedisInsightRepository::class)))->sample();

        return resolve(RedisInsightRepository::class)->latest()['connections'][0];
    }

    /**
     * Make the configured supervisors work queues on a Redis server that can not be reached.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function queuesOnUnreachableServer($app)
    {
        $app['config']->set([
            'horizon.env' => 'production',
            'horizon.environments' => ['production' => ['supervisor-1' => ['connection' => 'down', 'queue' => ['default'], 'maxProcesses' => 1]]],
            'queue.connections.down' => ['driver' => 'redis', 'connection' => 'down', 'queue' => 'default'],
            'database.redis.down' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'timeout' => 1],
        ]);
    }

    /**
     * Get a loop event of a master supervisor.
     *
     * @return \Laravel\Horizon\Events\MasterSupervisorLooped
     */
    protected function looped()
    {
        $master = Mockery::mock(MasterSupervisor::class)->shouldIgnoreMissing();
        $master->name = 'risa';

        return new MasterSupervisorLooped($master);
    }
}
