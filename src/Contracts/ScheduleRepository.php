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
     * Get a registered task.
     *
     * @param  string  $id
     * @return array|null
     */
    public function task($id);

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
     * Mark the due slots no scheduler ran or skipped as missed.
     *
     * @return void
     */
    public function detectMissed();

    /**
     * Get the host and time of the last tick a scheduler started.
     *
     * @return array|null
     */
    public function lastTick();

    /**
     * Determine if no scheduler started a tick for a couple of minutes.
     *
     * @return bool
     */
    public function stalled();

    /**
     * Pause a task on every scheduler.
     *
     * @param  string  $id
     * @return void
     */
    public function pause($id);

    /**
     * Resume a paused task.
     *
     * @param  string  $id
     * @return void
     */
    public function resume($id);

    /**
     * Get the IDs of the paused tasks.
     *
     * @return array
     */
    public function paused();

    /**
     * Determine if a task is paused.
     *
     * @param  string  $id
     * @return bool
     */
    public function isPaused($id);

    /**
     * Record that a run of a task was requested and queued.
     *
     * @param  string  $id
     * @param  string  $run
     * @param  string|null  $by
     * @return void
     */
    public function queueRun($id, $run, $by);

    /**
     * Update a requested run of a task.
     *
     * @param  string  $id
     * @param  string  $run
     * @param  array  $attributes
     * @return void
     */
    public function updateRun($id, $run, array $attributes);

    /**
     * Get the requested runs of a task, keyed by run ID and ordered by the time they were requested.
     *
     * @param  string  $id
     * @return array
     */
    public function runs($id);

    /**
     * Delete a task and its history.
     *
     * @param  string  $id
     * @return void
     */
    public function forget($id);
}
