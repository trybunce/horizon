<?php

namespace Laravel\Horizon\Tests\Unit;

use InvalidArgumentException;
use Laravel\Horizon\RedisInsight\Failure;
use Laravel\Horizon\Tests\UnitTest;
use RuntimeException;

class RedisInsightFailureTest extends UnitTest
{
    public function test_server_errors_are_named_by_their_code()
    {
        $this->assertSame('INFO failed (NOPERM)', Failure::describe('INFO', new RuntimeException("NOPERM User default has no permissions to run the 'info' command")));
        $this->assertSame('MEMORY USAGE failed (ERR)', Failure::describe('MEMORY USAGE', new RuntimeException("ERR unknown command 'MEMORY'")));
        $this->assertSame('SCAN failed (CLUSTERDOWN)', Failure::describe('SCAN', new RuntimeException('-CLUSTERDOWN The cluster is down')));
    }

    public function test_other_errors_are_named_by_their_class_so_no_host_is_shown()
    {
        $this->assertSame('INFO failed (RuntimeException)', Failure::describe('INFO', new RuntimeException('Connection refused [tcp://10.1.2.3:6379]')));
        $this->assertSame('INFO failed (InvalidArgumentException)', Failure::describe('INFO', new InvalidArgumentException('Redis connection [cache] not configured.')));
    }
}
