<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\RedisInsight\QueueSizes;
use Laravel\Horizon\RedisInsight\Sampler;
use Laravel\Horizon\Tests\Feature\Concerns\SwitchesRedisClients;
use Laravel\Horizon\Tests\IntegrationTest;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;

class QueueSizesTest extends IntegrationTest
{
    use SwitchesRedisClients;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'horizon.env' => 'production',
            'horizon.defaults' => [],
            'horizon.environments' => ['production' => [
                'supervisor-1' => ['connection' => 'redis', 'queue' => ['default', 'emails'], 'maxProcesses' => 1],
                'supervisor-2' => ['connection' => 'redis', 'queue' => ['idle'], 'maxProcesses' => 1],
            ]],
        ]);
    }

    #[DataProvider('redisClients')]
    public function test_the_jobs_of_each_configured_queue_are_measured_largest_first($client)
    {
        $this->useRedisClient($client);

        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\JobWithArguments(str_repeat('a', 5000), 1, 'secret'), '', 'emails');
        Queue::later(60, new Jobs\JobWithArguments(str_repeat('a', 5000), 1, 'secret'), '', 'emails');

        $queues = resolve(QueueSizes::class)->sample();

        $this->assertSame(['emails', 'default', 'idle'], array_column($queues, 'queue'));
        $this->assertSame(['redis', 'redis', 'redis'], array_column($queues, 'connection'));

        $this->assertSame([
            'connection' => 'redis', 'queue' => 'emails', 'available' => true, 'unavailable' => null,
            'ready_bytes' => $this->memoryUsage('queues:emails'), 'delayed_bytes' => $this->memoryUsage('queues:emails:delayed'), 'reserved_bytes' => 0,
            'bytes' => $this->memoryUsage('queues:emails') + $this->memoryUsage('queues:emails:delayed'),
        ], $queues[0]);

        $this->assertGreaterThan(5000, $queues[0]['delayed_bytes']);
        $this->assertSame(0, $queues[2]['bytes']);
    }

    #[DefineEnvironment('queueOnUnreachableServer')]
    public function test_a_queue_that_can_not_be_measured_is_unavailable()
    {
        config(['horizon.environments.production.supervisor-3' => ['connection' => 'down', 'queue' => ['lost'], 'maxProcesses' => 1]]);

        $queues = collect(resolve(QueueSizes::class)->sample())->keyBy('queue');

        $this->assertSame([false, null], [$queues['lost']['available'], $queues['lost']['bytes']]);
        $this->assertMatchesRegularExpression('/^MEMORY USAGE failed \(\w+\)$/', $queues['lost']['unavailable']);
        $this->assertTrue($queues['default']['available']);
    }

    public function test_the_queue_sizes_are_kept_with_the_keyspace_sample()
    {
        Queue::push(new Jobs\BasicJob);

        resolve(Sampler::class)->sample();

        $this->assertSame(['default', 'emails', 'idle'], array_column(resolve(RedisInsightRepository::class)->latest()['queues'], 'queue'));

        config(['horizon.redis_insight.keyspace_sample' => false]);

        resolve(Sampler::class)->sample();

        $this->assertSame([], resolve(RedisInsightRepository::class)->latest()['queues']);
    }

    /**
     * Get the bytes the given key of the default connection takes.
     *
     * @param  string  $key
     * @return int
     */
    protected function memoryUsage($key)
    {
        return (int) Redis::connection('default')->executeRaw(['MEMORY', 'USAGE', config('database.redis.options.prefix').$key, 'SAMPLES', '5']);
    }

    /**
     * Configure a queue connection on a Redis server that can not be reached.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function queueOnUnreachableServer($app)
    {
        $app['config']->set([
            'queue.connections.down' => ['driver' => 'redis', 'connection' => 'down', 'queue' => 'lost'],
            'database.redis.down' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'timeout' => 1],
        ]);
    }
}
