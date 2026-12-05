<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\RedisInsight\Sampler;
use Laravel\Horizon\Tests\IntegrationTest;

class RedisInsightTrendsTest extends IntegrationTest
{
    /**
     * The start of the trend bucket the tests begin in.
     */
    const BUCKET = 1700000100;

    protected function setUp(): void
    {
        parent::setUp();

        config(['horizon.trends' => ['interval' => 15, 'retention' => 1]]);

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::BUCKET));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_memory_and_evictions_are_kept_per_bucket()
    {
        $insights = resolve(RedisInsightRepository::class);

        $insights->record($this->snapshot(['used_memory' => 100, 'maxmemory' => 1000, 'mem_fragmentation_ratio' => 1.5, 'evicted_keys' => 10, 'expired_keys' => 50]));

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::BUCKET + 300));
        $insights->record($this->snapshot(['used_memory' => 300, 'maxmemory' => 1000, 'mem_fragmentation_ratio' => 1.2, 'evicted_keys' => 15, 'expired_keys' => 60]));

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::BUCKET + 600));
        $insights->record($this->snapshot(['used_memory' => 200, 'maxmemory' => 1000, 'mem_fragmentation_ratio' => 1.1, 'evicted_keys' => 17, 'expired_keys' => 60]));

        // The server restarted, so its counters started over...
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::BUCKET + 900));
        $insights->record($this->snapshot(['used_memory' => 50, 'maxmemory' => 2000, 'mem_fragmentation_ratio' => 1.0, 'evicted_keys' => 3, 'expired_keys' => 1]));

        $trends = $insights->trends();

        $this->assertSame([1699998300, 1699999200, 1700000100, 1700001000], $trends['labels']);
        $this->assertSame([
            'used_memory' => [null, null, 300, 50],
            'maxmemory' => [null, null, 1000, 2000],
            'fragmentation' => [null, null, 1.5, 1],
            'evicted' => [null, null, 7, 3],
            'expired' => [null, null, 10, 1],
        ], $trends['connections']->horizon);
    }

    public function test_a_node_of_a_cluster_starting_over_is_not_counted_as_new_evictions()
    {
        $insights = resolve(RedisInsightRepository::class);

        $insights->record($this->snapshot(['used_memory' => 100, 'evicted_keys' => 3000000, 'expired_keys' => 30], 3));

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::BUCKET + 300));
        $insights->record($this->snapshot(['used_memory' => 100, 'evicted_keys' => 2000000, 'expired_keys' => 20], 3));

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::BUCKET + 600));
        $insights->record($this->snapshot(['used_memory' => 100, 'evicted_keys' => 2000500, 'expired_keys' => 25], 3));

        $trends = $insights->trends()['connections']->horizon;

        $this->assertSame(500, end($trends['evicted']));
        $this->assertSame(5, end($trends['expired']));
    }

    public function test_unavailable_servers_are_left_out()
    {
        resolve(RedisInsightRepository::class)->record(['sampled_at' => static::BUCKET, 'connections' => [
            ['name' => 'horizon', 'available' => false, 'unavailable' => 'INFO failed (NOPERM)', 'info' => null],
        ]]);

        $this->assertSame([], (array) resolve(RedisInsightRepository::class)->trends()['connections']);
    }

    public function test_samples_of_the_servers_land_in_the_trends()
    {
        resolve(Sampler::class)->sample();

        $horizon = resolve(RedisInsightRepository::class)->trends()['connections']->horizon;

        $this->assertGreaterThan(0, end($horizon['used_memory']));
        $this->assertSame(0, end($horizon['evicted']));
        $this->assertNull($horizon['used_memory'][0]);
    }

    /**
     * Make a sample of the "horizon" server with the given INFO.
     *
     * @param  array  $info
     * @param  int  $nodes
     * @return array
     */
    protected function snapshot(array $info, $nodes = 1)
    {
        return ['sampled_at' => CarbonImmutable::now()->getTimestamp(), 'connections' => [
            ['name' => 'horizon', 'available' => true, 'unavailable' => null, 'nodes' => $nodes, 'info' => $info],
        ]];
    }
}
