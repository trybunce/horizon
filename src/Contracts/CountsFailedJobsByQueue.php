<?php

namespace Laravel\Horizon\Contracts;

interface CountsFailedJobsByQueue
{
    /**
     * Get the number of failed jobs for the given connection and queue.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return int
     */
    public function countFailedForQueue($connection, $queue);
}
