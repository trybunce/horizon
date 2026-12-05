<?php

namespace Laravel\Horizon\Tests\Unit;

use Laravel\Horizon\RedisInsight\EvictionPolicy;
use Laravel\Horizon\Tests\UnitTest;
use PHPUnit\Framework\Attributes\DataProvider;

class EvictionPolicyTest extends UnitTest
{
    #[DataProvider('policies')]
    public function test_each_policy_is_assessed($policy, $level)
    {
        $this->assertSame($level, EvictionPolicy::assess($policy, 1024)['level']);
    }

    public static function policies()
    {
        return [
            ['allkeys-lru', 'critical'],
            ['allkeys-lfu', 'critical'],
            ['allkeys-random', 'critical'],
            ['ALLKEYS-LRU', 'critical'],
            ['volatile-lru', 'warning'],
            ['volatile-lfu', 'warning'],
            ['volatile-random', 'warning'],
            ['volatile-ttl', 'warning'],
            ['noeviction', 'ok'],
            ['something-new', 'unknown'],
            ['', 'unknown'],
            [null, 'unknown'],
        ];
    }

    public function test_the_explanation_says_what_may_be_lost()
    {
        $this->assertStringContainsString('queued jobs', EvictionPolicy::assess('allkeys-lru', 1024)['explanation']);
        $this->assertStringContainsString('records', EvictionPolicy::assess('volatile-ttl', 1024)['explanation']);
        $this->assertSame('allkeys-lru', EvictionPolicy::assess('ALLKEYS-LRU')['policy']);
        $this->assertNull(EvictionPolicy::assess(null)['policy']);
    }

    public function test_the_explanation_notes_when_no_memory_limit_is_set()
    {
        $this->assertStringContainsString('No memory limit is set', EvictionPolicy::assess('allkeys-lru', 0)['explanation']);
        $this->assertStringNotContainsString('No memory limit is set', EvictionPolicy::assess('allkeys-lru', 1024)['explanation']);
        $this->assertStringNotContainsString('No memory limit is set', EvictionPolicy::assess('allkeys-lru', null)['explanation']);
        $this->assertSame('critical', EvictionPolicy::assess('allkeys-lru', 0)['level']);
    }
}
