<?php

namespace Laravel\Horizon\Tests\Unit;

use Laravel\Horizon\PayloadSizes;
use Laravel\Horizon\Tests\UnitTest;
use PHPUnit\Framework\Attributes\DataProvider;

class PayloadSizesTest extends UnitTest
{
    #[DataProvider('sizes')]
    public function test_each_size_falls_in_its_histogram_class($bytes, $class)
    {
        $this->assertSame($class, PayloadSizes::sizeClass($bytes));
    }

    public static function sizes()
    {
        return [
            [0, 0], [1024, 0], [1025, 1], [10240, 1], [10241, 2], [102400, 2],
            [102401, 3], [1048576, 3], [1048577, 4], [50000000, 4],
        ];
    }
}
