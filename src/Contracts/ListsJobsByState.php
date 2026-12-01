<?php

namespace Laravel\Horizon\Contracts;

interface ListsJobsByState
{
    /**
     * Get a chunk of reserved jobs, longest running first.
     *
     * @param  string|int|null  $afterIndex
     * @param  array  $filters
     * @return \Illuminate\Support\Collection
     */
    public function getReserved($afterIndex = null, array $filters = []);

    /**
     * Get a chunk of delayed jobs, soonest available first.
     *
     * @param  string|null  $type  "scheduled", "retry" or null for both
     * @param  string|int|null  $afterIndex
     * @param  array  $filters
     * @return \Illuminate\Support\Collection
     */
    public function getDelayed($type = null, $afterIndex = null, array $filters = []);

    /**
     * Get a chunk of the jobs waiting on the given queue, in the order they will be processed.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  string|int|null  $afterIndex
     * @param  array  $filters
     * @return \Illuminate\Support\Collection
     */
    public function getPendingForQueue($connection, $queue, $afterIndex = null, array $filters = []);

    /**
     * Get a chunk of the jobs of the given type that match the given filters.
     *
     * @param  string  $type  "reserved", "delayed", "pending", "completed", "silenced" or "failed"
     * @param  string|int|null  $afterIndex
     * @param  array  $filters  "name", "queue", "tag" and / or "delay_type"
     * @return \Illuminate\Support\Collection
     */
    public function getFiltered($type, $afterIndex = null, array $filters = []);

    /**
     * Get the number of reserved jobs.
     *
     * @return int
     */
    public function countReserved();

    /**
     * Get the number of delayed jobs.
     *
     * @return int
     */
    public function countDelayed();
}
