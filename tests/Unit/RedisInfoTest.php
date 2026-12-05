<?php

namespace Laravel\Horizon\Tests\Unit;

use Laravel\Horizon\RedisInsight\RedisInfo;
use Laravel\Horizon\Tests\UnitTest;

class RedisInfoTest extends UnitTest
{
    public function test_the_sections_predis_returns_are_parsed()
    {
        $this->assertSame([
            'redis_version' => '7.2.5',
            'used_memory' => 104857600,
            'used_memory_peak' => 209715200,
            'maxmemory' => 524288000,
            'maxmemory_policy' => 'allkeys-lru',
            'mem_fragmentation_ratio' => 1.37,
            'evicted_keys' => 17,
            'expired_keys' => 4521,
            'connected_clients' => 12,
        ], RedisInfo::parse($this->fixture('predis.php')));
    }

    public function test_the_flat_array_phpredis_returns_is_parsed()
    {
        $this->assertSame([
            'redis_version' => '6.2.14',
            'used_memory' => 2097152,
            'used_memory_peak' => 3145728,
            'maxmemory' => 0,
            'maxmemory_policy' => 'noeviction',
            'mem_fragmentation_ratio' => 2.5,
            'evicted_keys' => 0,
            'expired_keys' => 0,
            'connected_clients' => 4,
        ], RedisInfo::parse($this->fixture('phpredis.php')));
    }

    public function test_the_raw_text_of_info_is_parsed()
    {
        $this->assertSame([
            'redis_version' => '7.0.15',
            'used_memory' => 1048576,
            'used_memory_peak' => 2097152,
            'maxmemory' => 4194304,
            'maxmemory_policy' => 'volatile-ttl',
            'mem_fragmentation_ratio' => 1.05,
            'evicted_keys' => 2,
            'expired_keys' => 9,
            'connected_clients' => 7,
        ], RedisInfo::parse(file_get_contents(__DIR__.'/Fixtures/RedisInfo/info.txt')));
    }

    public function test_raw_text_with_either_line_ending_is_parsed()
    {
        $this->assertSame(1048576, RedisInfo::parse("# Memory\r\nused_memory:1048576\r\nmaxmemory:0\r\n")['used_memory']);
        $this->assertSame('noeviction', RedisInfo::parse("# Memory\nmaxmemory_policy:noeviction\n")['maxmemory_policy']);
    }

    public function test_only_the_selected_fields_are_kept()
    {
        foreach ([$this->fixture('predis.php'), $this->fixture('phpredis.php'), file_get_contents(__DIR__.'/Fixtures/RedisInfo/info.txt')] as $info) {
            $this->assertSame(array_keys(RedisInfo::FIELDS), array_keys(RedisInfo::parse($info)));
        }
    }

    public function test_missing_and_malformed_fields_are_null()
    {
        $parsed = RedisInfo::parse(['used_memory' => 'n/a', 'maxmemory_policy' => '', 'Memory' => ['maxmemory' => '100']]);

        $this->assertNull($parsed['used_memory']);
        $this->assertNull($parsed['maxmemory_policy']);
        $this->assertNull($parsed['redis_version']);
        $this->assertSame(100, $parsed['maxmemory']);
        $this->assertSame(array_fill_keys(array_keys(RedisInfo::FIELDS), null), RedisInfo::parse(false));
    }

    public function test_the_nodes_of_a_cluster_are_combined()
    {
        $node = fn (array $values) => array_merge(array_fill_keys(array_keys(RedisInfo::FIELDS), null), $values);

        $this->assertSame([
            'redis_version' => '7.0.15',
            'used_memory' => 300,
            'used_memory_peak' => 700,
            'maxmemory' => 3000,
            'maxmemory_policy' => 'allkeys-lru',
            'mem_fragmentation_ratio' => 1.8,
            'evicted_keys' => 5,
            'expired_keys' => 30,
            'connected_clients' => 9,
        ], RedisInfo::combine([
            $node(['redis_version' => '7.2.5', 'used_memory' => 100, 'used_memory_peak' => 300, 'maxmemory' => 1000, 'maxmemory_policy' => 'noeviction', 'mem_fragmentation_ratio' => 1.2, 'evicted_keys' => 0, 'expired_keys' => 10, 'connected_clients' => 4]),
            $node(['redis_version' => '7.0.15', 'used_memory' => 200, 'used_memory_peak' => 400, 'maxmemory' => 2000, 'maxmemory_policy' => 'allkeys-lru', 'mem_fragmentation_ratio' => 1.8, 'evicted_keys' => 5, 'expired_keys' => 20, 'connected_clients' => 5]),
        ]));
    }

    public function test_a_cluster_has_no_memory_limit_when_a_node_has_none()
    {
        $node = fn (array $values) => array_merge(array_fill_keys(array_keys(RedisInfo::FIELDS), null), $values);

        $combined = RedisInfo::combine([
            $node(['maxmemory' => 1000, 'maxmemory_policy' => 'volatile-lru']),
            $node(['maxmemory' => 0, 'maxmemory_policy' => 'noeviction']),
        ]);

        $this->assertSame([0, 'volatile-lru', null], [$combined['maxmemory'], $combined['maxmemory_policy'], $combined['used_memory']]);
    }

    /**
     * Get the INFO response of the given fixture file.
     *
     * @param  string  $file
     * @return array
     */
    protected function fixture($file)
    {
        return require __DIR__.'/Fixtures/RedisInfo/'.$file;
    }
}
