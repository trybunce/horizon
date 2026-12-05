<?php

namespace Laravel\Horizon\Contracts;

interface RedisInsightRepository
{
    /**
     * Keep the given sample of the Redis servers as the latest.
     *
     * @param  array  $snapshot
     * @return void
     */
    public function record(array $snapshot);

    /**
     * Get the latest sample of the Redis servers, if one was taken.
     *
     * @return array|null
     */
    public function latest();
}
