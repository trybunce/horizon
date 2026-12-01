<?php

namespace Laravel\Horizon\Tests\Unit;

use Laravel\Horizon\MemoryLimit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MemoryLimitTest extends TestCase
{
    #[DataProvider('limits')]
    public function test_limits_are_converted_to_bytes($limit, $bytes)
    {
        $this->assertSame($bytes, MemoryLimit::toBytes($limit));
    }

    public static function limits()
    {
        return [
            'plain number is megabytes' => [128, 128 * 1024 * 1024],
            'numeric string is megabytes' => ['64', 64 * 1024 * 1024],
            'fractional megabytes' => [0.5, 512 * 1024],
            'kilobytes' => ['512K', 512 * 1024],
            'megabytes' => ['512M', 512 * 1024 * 1024],
            'gigabytes' => ['1G', 1024 * 1024 * 1024],
            'lowercase with byte suffix and space' => ['1.5 gb', (int) (1.5 * 1024 * 1024 * 1024)],
            'zero' => [0, 0],
            'empty' => ['', null],
            'null' => [null, null],
            'unknown unit' => ['12T', null],
            'text' => ['lots', null],
        ];
    }

    public function test_a_percentage_is_of_the_php_memory_limit()
    {
        $original = ini_get('memory_limit');

        try {
            ini_set('memory_limit', '512M');
            $this->assertSame(256 * 1024 * 1024, MemoryLimit::toBytes('50%'));

            ini_set('memory_limit', '-1');
            $this->assertNull(MemoryLimit::toBytes('50%'));
        } finally {
            ini_set('memory_limit', $original);
        }
    }

    public function test_limits_with_units_are_given_to_workers_in_whole_megabytes()
    {
        $this->assertSame(128, MemoryLimit::forWorker(128));
        $this->assertSame('64', MemoryLimit::forWorker('64'));
        $this->assertSame(1024, MemoryLimit::forWorker('1G'));
        $this->assertSame(512, MemoryLimit::forWorker('512M'));
        $this->assertSame(1, MemoryLimit::forWorker('100K'));
        $this->assertSame('50%', MemoryLimit::forWorker('50%'));
    }
}
