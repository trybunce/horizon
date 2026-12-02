<?php

namespace Laravel\Horizon;

class WeightedQueueOrder
{
    /**
     * The callback that returns a random number from 0 (inclusive) to 1 (exclusive).
     *
     * @var callable(): float
     */
    protected $random;

    /**
     * Create a new weighted queue order instance.
     *
     * @param  (callable(): float)|null  $random
     */
    public function __construct(?callable $random = null)
    {
        $this->random = $random ?? fn () => mt_rand() / (mt_getrandmax() + 1);
    }

    /**
     * Order the given queues by a weighted draw without replacement.
     *
     * Each round picks one of the remaining queues with a probability proportional
     * to its weight and appends it to the order, until no queues are remaining.
     *
     * @param  array<int, string>  $queues
     * @param  array<string, int>  $weights
     * @return array<int, string>
     */
    public function draw(array $queues, array $weights): array
    {
        $queues = array_values($queues);

        $remainingWeights = array_map(fn ($queue) => $this->weightOf($queue, $weights), $queues);

        $order = [];

        while (! empty($remainingWeights)) {
            $index = $this->pick($remainingWeights);

            $order[] = $queues[$index];

            unset($remainingWeights[$index]);
        }

        return $order;
    }

    /**
     * Pick a key of the given weights with a probability proportional to its weight.
     *
     * The weights are laid end to end on a line from 0 to their total, and the
     * key whose segment contains a random point on that line is the one picked.
     *
     * @param  array<int, int>  $weights
     * @return int
     */
    protected function pick(array $weights)
    {
        $point = ($this->random)() * array_sum($weights);

        foreach ($weights as $index => $weight) {
            if ($point < $weight) {
                return $index;
            }

            $point -= $weight;
        }

        // Only reachable when the random number is 1 or rounding pushes the point past the end...
        return array_key_last($weights);
    }

    /**
     * Get the weight of the given queue, where missing and non-positive weights count as 1.
     *
     * @param  string  $queue
     * @param  array<string, int>  $weights
     * @return int
     */
    protected function weightOf($queue, array $weights)
    {
        $weight = (int) ($weights[$queue] ?? 1);

        return $weight > 0 ? $weight : 1;
    }
}
