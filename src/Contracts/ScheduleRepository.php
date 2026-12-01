<?php

namespace Laravel\Horizon\Contracts;

interface ScheduleRepository
{
    /**
     * Record that a scheduler on the given host started working through a minute.
     *
     * @param  string  $host
     * @param  string  $environment
     * @param  int  $minute
     * @return string
     */
    public function startTick($host, $environment, $minute);

    /**
     * Record that a scheduler finished working through its minute.
     *
     * @param  string  $tick
     * @return void
     */
    public function finishTick($tick);

    /**
     * Register the tasks a scheduler considers on a tick and drop the tasks no scheduler reports anymore.
     *
     * @param  array  $tasks
     * @param  string  $host
     * @param  int  $minute
     * @return void
     */
    public function register(array $tasks, $host, $minute);

    /**
     * Merge a report into the mark of a task for the given minute.
     *
     * @param  string  $id
     * @param  int  $minute
     * @param  array  $report
     * @param  int  $runs
     * @return void
     */
    public function record($id, $minute, array $report, $runs = 0);

    /**
     * Get the minute and mark of the newest run of a task still running on the given host.
     *
     * @param  string  $id
     * @param  string  $host
     * @return array|null
     */
    public function running($id, $host);

    /**
     * Get all of the registered tasks.
     *
     * @return array
     */
    public function tasks();

    /**
     * Get the marks of a task, keyed and ordered by minute.
     *
     * @param  string  $id
     * @return array
     */
    public function marks($id);

    /**
     * Get the hosts of the schedulers that reported recently.
     *
     * @return array
     */
    public function hosts();

    /**
     * Delete a task and its history.
     *
     * @param  string  $id
     * @return void
     */
    public function forget($id);
}
