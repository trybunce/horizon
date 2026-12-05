<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\RedisInsight\RedisInfo;
use Laravel\Horizon\RedisInsight\Sampler;
use Laravel\Horizon\Tests\Feature\Concerns\SwitchesRedisClients;
use Laravel\Horizon\Tests\IntegrationTest;
use PHPUnit\Framework\Attributes\DataProvider;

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

    public function test_the_sample_holds_no_paths_or_hosts()
    {
        resolve(Sampler::class)->sample();

        $stored = Redis::connection('horizon')->get('redis_insight:latest');

        foreach (['config_file', 'executable', '"os"', 'run_id', 'tcp_port', '127.0.0.1', 'localhost'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    public function test_the_latest_sample_is_kept_for_the_trends_retention()
    {
        config(['horizon.trends' => ['interval' => 15, 'retention' => 2]]);

        resolve(Sampler::class)->sample();

        $this->assertEqualsWithDelta(7200, Redis::connection('horizon')->ttl('redis_insight:latest'), 5);
    }
}
