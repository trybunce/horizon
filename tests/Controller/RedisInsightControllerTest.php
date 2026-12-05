<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Carbon;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\RedisInsight\Sampler;
use Laravel\Horizon\Tests\ControllerTest;

class RedisInsightControllerTest extends ControllerTest
{
    public function test_nothing_is_reported_before_the_first_sample()
    {
        $this->actingAs(new Fakes\User)->getJson('/horizon/api/redis')
            ->assertOk()
            ->assertJson(['enabled' => true, 'interval' => 300, 'sampled_at' => null, 'connections' => [], 'keyspace' => null, 'queues' => []])
            ->assertJsonPath('trends.connections', []);
    }

    public function test_the_memory_and_evictions_over_the_trends_window_are_reported()
    {
        config(['horizon.trends' => ['interval' => 60, 'retention' => 3]]);

        $this->travelTo(Carbon::createFromTimestamp(1700000000));
        resolve(RedisInsightRepository::class)->record(['sampled_at' => 1700000000, 'connections' => [$this->server('horizon', ['used_memory' => 100, 'maxmemory' => 0, 'evicted_keys' => 4])]]);

        $this->travelTo(Carbon::createFromTimestamp(1700000300));
        resolve(RedisInsightRepository::class)->record(['sampled_at' => 1700000300, 'connections' => [$this->server('horizon', ['used_memory' => 200, 'maxmemory' => 0, 'evicted_keys' => 9])]]);

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/redis')->assertOk();

        $response->assertJsonPath('trends.labels', [1699992000, 1699995600, 1699999200]);
        $response->assertJsonPath('trends.connections.horizon.used_memory', [null, null, 200]);
        $response->assertJsonPath('trends.connections.horizon.evicted', [null, null, 5]);
    }

    public function test_the_latest_sample_is_reported_with_the_memory_and_the_eviction_policy()
    {
        resolve(RedisInsightRepository::class)->record([
            'sampled_at' => 1700000000,
            'connections' => [
                $this->server('horizon', ['used_memory' => 400, 'maxmemory' => 1000, 'maxmemory_policy' => 'allkeys-lru']),
                $this->server('queues', ['used_memory' => 400, 'maxmemory' => 0, 'maxmemory_policy' => 'volatile-ttl']),
                ['name' => 'down', 'available' => false, 'unavailable' => 'INFO failed (NOPERM)', 'nodes' => null, 'info' => null],
            ],
            'keyspace' => ['available' => true, 'complete' => true, 'sampled_keys' => 3, 'sampled_bytes' => 300, 'families' => [['family' => 'jobs', 'label' => 'Job records', 'keys' => 3, 'bytes' => 300]]],
            'queues' => [['connection' => 'redis', 'queue' => 'default', 'available' => true, 'bytes' => 120]],
        ]);

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/redis')->assertOk();

        $response->assertJsonPath('sampled_at', 1700000000);
        $response->assertJsonPath('connections.0.memory', ['used' => 400, 'peak' => null, 'limit' => 1000, 'ratio' => 0.4, 'fullest_node' => null]);
        $response->assertJsonPath('connections.0.policy.level', 'critical');
        $response->assertJsonPath('connections.0.policy.policy', 'allkeys-lru');
        $response->assertJsonPath('connections.1.memory.limit', null);
        $response->assertJsonPath('connections.1.memory.ratio', null);
        $response->assertJsonPath('connections.1.policy.level', 'warning');
        $response->assertJsonPath('connections.2.policy', null);
        $response->assertJsonPath('connections.2.unavailable', 'INFO failed (NOPERM)');
        $response->assertJsonPath('keyspace.families.0.family', 'jobs');
        $response->assertJsonPath('queues.0.bytes', 120);
    }

    public function test_the_fullest_node_of_a_cluster_is_reported()
    {
        resolve(RedisInsightRepository::class)->record(['sampled_at' => 1700000000, 'connections' => [
            $this->server('horizon', ['used_memory' => 600, 'maxmemory' => 2000]) + ['nodes' => 2, 'node_memory' => [
                ['used_memory' => 100, 'maxmemory' => 1000], ['used_memory' => 500, 'maxmemory' => 1000],
            ]],
        ]]);

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/redis')
            ->assertOk()
            ->assertJsonPath('connections.0.memory.ratio', 0.3)
            ->assertJsonPath('connections.0.memory.fullest_node', ['used' => 500, 'limit' => 1000, 'ratio' => 0.5]);
    }

    public function test_a_real_sample_is_reported()
    {
        resolve(Sampler::class)->sample();

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/redis')->assertOk();

        $response->assertJsonPath('connections.0.name', 'horizon');
        $this->assertGreaterThan(0, $response->json('connections.0.memory.used'));
        $this->assertContains($response->json('connections.0.policy.level'), ['ok', 'warning', 'critical']);
    }

    public function test_nothing_is_reported_when_disabled()
    {
        config(['horizon.redis_insight.enabled' => false]);

        resolve(Sampler::class)->sample();

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/redis')
            ->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('connections', []);
    }

    public function test_the_report_needs_horizon_access()
    {
        Horizon::auth(fn () => false);

        $this->getJson('/horizon/api/redis')->assertForbidden();
    }

    /**
     * Make an available sampled server with the given INFO.
     *
     * @param  string  $name
     * @param  array  $info
     * @return array
     */
    protected function server($name, array $info)
    {
        return ['name' => $name, 'horizon' => $name === 'horizon', 'cluster' => false, 'available' => true, 'unavailable' => null, 'nodes' => 1, 'info' => $info];
    }
}
