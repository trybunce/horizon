<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Contracts\RedisInsightRepository;

class RedisChecksTest extends AlertTestCase
{
    public function test_redis_memory_high_fires_once_memory_stayed_above_the_threshold()
    {
        $this->onlyCheck('redis_memory_high');

        $this->sampled([
            $this->server('horizon', ['used_memory' => 900, 'maxmemory' => 1000, 'maxmemory_policy' => 'noeviction']),
            $this->server('queues', ['used_memory' => 500, 'maxmemory' => 1000, 'maxmemory_policy' => 'noeviction']),
            $this->server('unlimited', ['used_memory' => 5000, 'maxmemory' => 0, 'maxmemory_policy' => 'noeviction']),
            ['name' => 'down', 'available' => false, 'unavailable' => 'INFO failed (NOPERM)', 'info' => null],
        ]);

        $this->runChecks();
        $this->assertSame([], $this->notifier->sent);

        $this->travel(300)->seconds();
        $this->runChecks();

        $this->assertSame(['redis_memory_high:horizon'], $this->keysOf('redis_memory_high'));

        $alert = $this->states()['redis_memory_high:horizon']->alert;

        $this->assertSame('warning', $alert->severity);
        $this->assertSame('Redis horizon is 90% full', $alert->title);
        $this->assertStringContainsString('refuses writes', $alert->summary);
        $this->assertSame(['connection' => 'horizon', 'used_memory' => 900, 'maxmemory' => 1000, 'percent' => 90, 'policy' => 'noeviction', 'threshold' => 85, 'fullest_node' => false], $alert->context);
        $this->assertCount(1, $this->notifier->sent);
    }

    public function test_redis_memory_high_takes_its_threshold_from_the_settings()
    {
        $this->onlyCheck('redis_memory_high', ['for' => 0, 'threshold' => 50]);

        $this->sampled([$this->server('queues', ['used_memory' => 500, 'maxmemory' => 1000, 'maxmemory_policy' => 'allkeys-lru'])]);

        $this->runChecks();

        $this->assertSame(['redis_memory_high:queues'], $this->keysOf('redis_memory_high'));
        $this->assertStringContainsString('evicts keys', $this->states()['redis_memory_high:queues']->alert->summary);
    }

    public function test_redis_memory_high_fires_when_one_node_of_a_cluster_is_full()
    {
        $this->onlyCheck('redis_memory_high', ['for' => 0]);

        $this->sampled([$this->server('clustered', ['used_memory' => 1150, 'maxmemory' => 3000, 'maxmemory_policy' => 'noeviction']) + ['nodes' => 3, 'node_memory' => [
            ['used_memory' => 100, 'maxmemory' => 1000],
            ['used_memory' => 950, 'maxmemory' => 1000],
            ['used_memory' => 100, 'maxmemory' => 0],
        ]]]);

        $this->runChecks();

        $alert = $this->states()['redis_memory_high:clustered']->alert;

        $this->assertSame('Redis clustered is 95% full', $alert->title);
        $this->assertStringContainsString('The fullest node of the Redis cluster', $alert->summary);
        $this->assertSame([950, 1000, 95, true], [$alert->context['used_memory'], $alert->context['maxmemory'], $alert->context['percent'], $alert->context['fullest_node']]);
    }

    public function test_redis_memory_high_is_not_running_without_redis_insight()
    {
        config(['horizon.redis_insight.enabled' => false]);
        $this->onlyCheck('redis_memory_high');

        $this->runChecks();

        $this->assertStringContainsString('horizon.redis_insight.enabled', app(AlertRepository::class)->checkStatuses()['redis_memory_high']['unavailable']);
    }

    public function test_redis_eviction_policy_fires_at_once_with_the_severity_of_the_policy()
    {
        $this->onlyCheck('redis_eviction_policy');

        $this->sampled([
            $this->server('horizon', ['maxmemory' => 1000, 'maxmemory_policy' => 'allkeys-lru']),
            $this->server('queues', ['maxmemory' => 1000, 'maxmemory_policy' => 'volatile-ttl']),
            $this->server('safe', ['maxmemory' => 1000, 'maxmemory_policy' => 'noeviction']),
            ['name' => 'down', 'available' => false, 'unavailable' => 'INFO failed (NOPERM)', 'info' => null],
        ]);

        $this->runChecks();

        $this->assertSame(['redis_eviction_policy:horizon', 'redis_eviction_policy:queues'], $this->keysOf('redis_eviction_policy'));
        $this->assertSame('critical', $this->states()['redis_eviction_policy:horizon']->alert->severity);
        $this->assertSame('warning', $this->states()['redis_eviction_policy:queues']->alert->severity);
        $this->assertStringContainsString('queued jobs', $this->states()['redis_eviction_policy:horizon']->alert->summary);
        $this->assertSame(['connection' => 'queues', 'policy' => 'volatile-ttl', 'maxmemory' => 1000], $this->states()['redis_eviction_policy:queues']->alert->context);
        $this->assertCount(2, $this->notifier->sent);
    }

    public function test_redis_eviction_policy_reminds_once_a_day_and_recovers_with_a_safe_policy()
    {
        $this->onlyCheck('redis_eviction_policy');

        $this->sampled([$this->server('horizon', ['maxmemory' => 1000, 'maxmemory_policy' => 'allkeys-lru'])]);
        $this->runChecks();

        $this->travel(3600)->seconds();
        $this->runChecks();
        $this->assertCount(1, $this->notifier->sent);

        $this->travel(86400)->seconds();
        $this->runChecks();
        $this->assertCount(2, $this->notifier->sent);

        $this->sampled([$this->server('horizon', ['maxmemory' => 1000, 'maxmemory_policy' => 'noeviction'])]);
        $this->runChecks();

        $this->assertSame([], $this->keysOf('redis_eviction_policy'));
    }

    /**
     * Keep a sample of the given servers as the latest.
     *
     * @param  array  $connections
     * @return void
     */
    protected function sampled(array $connections)
    {
        app(RedisInsightRepository::class)->record(['sampled_at' => now()->getTimestamp(), 'connections' => $connections]);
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
        return ['name' => $name, 'available' => true, 'unavailable' => null, 'nodes' => 1, 'info' => $info];
    }
}
