<?php

namespace Laravel\Horizon\Repositories;

use Carbon\CarbonImmutable;

trait UsesTrendBuckets
{
    /**
     * Get the start of the bucket the current time falls in.
     *
     * @return int
     */
    protected function bucket()
    {
        return intdiv(CarbonImmutable::now()->getTimestamp(), $this->interval()) * $this->interval();
    }

    /**
     * Get the start of every bucket kept, from the oldest to the current one.
     *
     * @return array<int, int>
     */
    protected function buckets()
    {
        return range($this->oldestBucket($current = $this->bucket()), $current, $this->interval());
    }

    /**
     * Get the oldest bucket kept when the given bucket is the current one.
     *
     * @param  int  $current
     * @return int
     */
    protected function oldestBucket($current)
    {
        return $current - ($this->bucketsKept() - 1) * $this->interval();
    }

    /**
     * Get the number of buckets kept over the retention period.
     *
     * @return int
     */
    protected function bucketsKept()
    {
        return max((int) floor(max((float) config('horizon.trends.retention', 24), 0) * 3600 / $this->interval()), 1);
    }

    /**
     * Get the length of a bucket in seconds.
     *
     * @return int
     */
    protected function interval()
    {
        return max((int) config('horizon.trends.interval', 15), 1) * 60;
    }
}
