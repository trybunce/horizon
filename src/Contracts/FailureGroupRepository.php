<?php

namespace Laravel\Horizon\Contracts;

use Laravel\Horizon\FailureFingerprint;

interface FailureGroupRepository
{
    /**
     * Record the given failed job in the group of its fingerprint.
     *
     * @param  \Laravel\Horizon\FailureFingerprint  $fingerprint
     * @param  string  $id
     * @param  string  $queue
     * @return string "new" when the failure started the group, "regressed" when it reopened it, otherwise "seen"
     */
    public function record(FailureFingerprint $fingerprint, $id, $queue);

    /**
     * Find the group with the given fingerprint.
     *
     * @param  string  $fingerprint
     * @return object|null
     */
    public function find($fingerprint);

    /**
     * Get a page of groups matching the filters after the given index, the most recently seen or the most failed first.
     *
     * @param  int|null  $afterIndex
     * @param  int  $limit
     * @param  string  $sort  "last_seen" or "count"
     * @param  array{job?: string, queue?: string, state?: string, since?: int}  $filters
     * @return \Illuminate\Support\Collection
     */
    public function paginate($afterIndex = null, $limit = 50, $sort = 'last_seen', array $filters = []);

    /**
     * Get the IDs of the jobs of the given group that failed between the given times, newest first.
     *
     * @param  string  $fingerprint
     * @param  int  $offset
     * @param  int  $limit
     * @param  int|float|null  $since
     * @param  int|float|null  $until
     * @return array<int, string>
     */
    public function jobIds($fingerprint, $offset = 0, $limit = 50, $since = null, $until = null);

    /**
     * Count the jobs of the given group that failed between the given times.
     *
     * @param  string  $fingerprint
     * @param  int|float|null  $since
     * @param  int|float|null  $until
     * @return int
     */
    public function countJobs($fingerprint, $since = null, $until = null);

    /**
     * Get the fingerprint and the exception's class and message kept with each of the given failed jobs.
     *
     * @param  array<int, string>  $ids
     * @return array<string, array{fingerprint: string|null, exception: string|null, message: string|null}>
     */
    public function failures(array $ids);

    /**
     * Count the groups that are open and resolved.
     *
     * @return array{open: int, resolved: int}
     */
    public function counts();

    /**
     * Get the open groups that started, or came back after they were resolved, at or after the given UNIX time.
     *
     * @param  int  $timestamp
     * @return array<int, object>
     */
    public function openedSince($timestamp);

    /**
     * Mark the group with the given fingerprint as resolved.
     *
     * @param  string  $fingerprint
     * @return bool
     */
    public function resolve($fingerprint);

    /**
     * Mark the group with the given fingerprint as open again.
     *
     * @param  string  $fingerprint
     * @return bool
     */
    public function reopen($fingerprint);

    /**
     * Delete the group with the given fingerprint, leaving its failed jobs alone.
     *
     * @param  string  $fingerprint
     * @return void
     */
    public function delete($fingerprint);

    /**
     * Get the start of each ten minute bucket of the last day and the failures of each group in them.
     *
     * @param  array<int, string>  $fingerprints
     * @return array{labels: array<int, int>, counts: array<string, array<int, int>>}
     */
    public function sparklines(array $fingerprints);

    /**
     * Remove the jobs that failed before the failed job retention from their groups.
     *
     * @return void
     */
    public function trim();
}
