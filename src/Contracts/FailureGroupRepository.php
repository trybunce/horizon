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
