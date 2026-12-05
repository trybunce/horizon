<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\Contracts\TagRepository;
use Laravel\Horizon\RedisInsight\KeyspaceSampler;
use Laravel\Horizon\RedisInsight\RedisClient;
use Laravel\Horizon\RedisInsight\Sampler;
use Laravel\Horizon\Tests\Feature\Concerns\SwitchesRedisClients;
use Laravel\Horizon\Tests\IntegrationTest;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class KeyspaceSampleTest extends IntegrationTest
{
    use SwitchesRedisClients;

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('REDIS_CLUSTER_HOSTS_AND_PORTS')) {
            $this->markTestSkipped('Counting every key needs a single Redis node.');
        }
    }

    #[DataProvider('redisClients')]
    public function test_horizons_keys_are_counted_and_measured_by_family($client)
    {
        $this->useRedisClient($client);

        resolve(TagRepository::class)->monitor('first');

        $first = Queue::push(new Jobs\BasicJob);
        $second = Queue::push(new Jobs\BasicJob);

        resolve(TagRepository::class)->add($first, ['first']);
        Redis::connection('horizon')->set('masters', 'x');

        $sample = resolve(KeyspaceSampler::class)->sample();

        $families = collect($sample['families'])->keyBy('family');

        $this->assertTrue($sample['available']);
        $this->assertTrue($sample['complete']);
        $this->assertSame(2, $families['jobs']['keys']);
        $this->assertSame(2, $families['tags']['keys']);
        $this->assertSame(1, $families['other']['keys']);
        $this->assertGreaterThanOrEqual(2, $families['job_lists']['keys']);
        $this->assertGreaterThan(0, $families['insights']['keys']);
        $this->assertSame(
            array_sum(array_map(fn ($key) => (int) Redis::connection('horizon')->executeRaw(['MEMORY', 'USAGE', $this->prefixed($key), 'SAMPLES', '5']), [$first, $second])),
            $families['jobs']['bytes']
        );
        $this->assertSame(count(Redis::connection('horizon')->keys('*')), $sample['sampled_keys']);
        $this->assertSame(array_sum(array_column($sample['families'], 'bytes')), $sample['sampled_bytes']);
        $this->assertSame('Job records', $families['jobs']['label']);
    }

    public function test_keys_outside_horizons_prefix_are_left_out()
    {
        Queue::push(new Jobs\BasicJob);
        Redis::connection('default')->set('unrelated', 'x');

        $sample = resolve(KeyspaceSampler::class)->sample();

        $this->assertSame(count(Redis::connection('horizon')->keys('*')), $sample['sampled_keys']);
        $this->assertNotContains('other', array_column($sample['families'], 'family'));
    }

    public function test_the_sample_stops_at_the_most_keys()
    {
        config(['horizon.redis_insight.max_keys' => 3]);

        foreach (range(1, 3) as $index) {
            Queue::push(new Jobs\BasicJob);
        }

        $sample = resolve(KeyspaceSampler::class)->sample();

        $this->assertFalse($sample['complete']);
        $this->assertSame(3, $sample['sampled_keys']);
    }

    public function test_the_sample_stops_once_the_time_budget_is_spent()
    {
        Redis::connection('horizon')->pipeline(function ($pipe) {
            foreach (range(1, 3000) as $index) {
                $pipe->set('measured_'.$index, 'x');
            }
        });

        config(['horizon.redis_insight.time_budget_ms' => 0]);

        $partial = resolve(KeyspaceSampler::class)->sample();

        config(['horizon.redis_insight.time_budget_ms' => 60000, 'horizon.redis_insight.max_keys' => 5000]);

        $full = resolve(KeyspaceSampler::class)->sample();

        $this->assertFalse($partial['complete']);
        $this->assertGreaterThan(0, $partial['sampled_keys']);
        $this->assertLessThan(3000, $partial['sampled_keys']);
        $this->assertTrue($full['complete']);
        $this->assertSame(3000, $full['sampled_keys']);
    }

    public function test_keys_are_counted_without_bytes_when_memory_usage_is_not_supported()
    {
        Queue::push(new Jobs\BasicJob);

        $sampler = new class(app('redis')) extends KeyspaceSampler
        {
            protected function client($connection)
            {
                return new class($connection) extends RedisClient
                {
                    public function memoryUsage(array $keys, $samples = 5)
                    {
                        throw new RuntimeException("ERR unknown command 'MEMORY', with args beginning with: 'USAGE'");
                    }
                };
            }
        };

        $sample = $sampler->sample();

        $this->assertTrue($sample['available']);
        $this->assertTrue($sample['complete']);
        $this->assertSame('MEMORY USAGE failed (ERR)', $sample['sizes_unavailable']);
        $this->assertSame(count(Redis::connection('horizon')->keys('*')), $sample['sampled_keys']);
        $this->assertNull($sample['sampled_bytes']);
        $this->assertSame([1, null], [collect($sample['families'])->firstWhere('family', 'jobs')['keys'], collect($sample['families'])->firstWhere('family', 'jobs')['bytes']]);
    }

    public function test_the_sample_is_unavailable_when_the_keys_can_not_be_scanned()
    {
        $sampler = new class(app('redis')) extends KeyspaceSampler
        {
            protected function client($connection)
            {
                return new class($connection) extends RedisClient
                {
                    public function scan($node, $cursor, $match, $count)
                    {
                        throw new RuntimeException("NOPERM this user has no permissions to run the 'scan' command");
                    }
                };
            }
        };

        $sample = $sampler->sample();

        $this->assertSame([false, 'SCAN failed (NOPERM)', []], [$sample['available'], $sample['unavailable'], $sample['families']]);
    }

    public function test_the_keyspace_sample_is_kept_with_the_servers()
    {
        Queue::push(new Jobs\BasicJob);

        resolve(Sampler::class)->sample();

        $this->assertTrue(resolve(RedisInsightRepository::class)->latest()['keyspace']['complete']);

        config(['horizon.redis_insight.keyspace_sample' => false]);

        resolve(Sampler::class)->sample();

        $this->assertNull(resolve(RedisInsightRepository::class)->latest()['keyspace']);
    }

    /**
     * Get the given key with Horizon's prefix.
     *
     * @param  string  $key
     * @return string
     */
    protected function prefixed($key)
    {
        return config('horizon.prefix').$key;
    }
}
