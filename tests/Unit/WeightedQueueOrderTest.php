<?php

namespace Laravel\Horizon\Tests\Unit;

use Laravel\Horizon\Tests\UnitTest;
use Laravel\Horizon\WeightedQueueOrder;

class WeightedQueueOrderTest extends UnitTest
{
    public function test_queues_are_ordered_by_the_drawn_random_numbers()
    {
        $order = new WeightedQueueOrder($this->randomNumbers([0.9, 0.5]));

        // Weights 3:2:1 split [0, 6) into high [0, 3), default [3, 5) and low [5, 6), so 0.9 * 6 = 5.4 picks "low".
        // The remaining high [0, 3) and default [3, 5) split [0, 5), so 0.5 * 5 = 2.5 picks "high"...
        $this->assertSame(
            ['low', 'high', 'default'],
            $order->draw(['high', 'default', 'low'], ['high' => 3, 'default' => 2, 'low' => 1])
        );
    }

    public function test_missing_and_non_positive_weights_count_as_one()
    {
        $order = new WeightedQueueOrder($this->randomNumbers([0.1, 0.9]));

        // Every queue weighs 1, so 0.1 * 3 = 0.3 picks "a" and then 0.9 * 2 = 1.8 picks "c"...
        $this->assertSame(['a', 'c', 'b'], $order->draw(['a', 'b', 'c'], ['a' => 0, 'b' => -5]));
    }

    public function test_the_first_queue_is_picked_in_proportion_to_its_weight()
    {
        $order = new WeightedQueueOrder;

        $firstPicks = ['high' => 0, 'default' => 0, 'low' => 0];

        for ($i = 0; $i < 10000; $i++) {
            $firstPicks[$order->draw(['high', 'default', 'low'], ['high' => 3, 'default' => 2, 'low' => 1])[0]]++;
        }

        $this->assertEqualsWithDelta(3 / 6, $firstPicks['high'] / 10000, 0.025);
        $this->assertEqualsWithDelta(2 / 6, $firstPicks['default'] / 10000, 0.025);
        $this->assertEqualsWithDelta(1 / 6, $firstPicks['low'] / 10000, 0.025);
    }

    /**
     * Get a random number generator that returns the given numbers in order.
     *
     * @param  array<int, float>  $numbers
     * @return callable(): float
     */
    protected function randomNumbers(array $numbers)
    {
        return function () use (&$numbers) {
            return array_shift($numbers) ?? 0.0;
        };
    }
}
