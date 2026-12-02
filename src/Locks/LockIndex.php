<?php

namespace Laravel\Horizon\Locks;

use Illuminate\Support\Carbon;
use Laravel\Horizon\LuaScripts;
use RuntimeException;
use Throwable;

class LockIndex extends InsightRepository
{
    /**
     * The maximum number of locks kept in the index.
     *
     * @var int
     */
    const MAX_ENTRIES = 1000;

    /**
     * The number of seconds after which a lock whose job was never queued is flagged.
     *
     * @var int
     */
    const UNLINKED_AFTER = 600;

    /**
     * The number of seconds a job that is unique until processing may run its middleware before its lock is flagged.
     *
     * @var int
     */
    const STARTED_AFTER = 60;

    /**
     * Add the unique lock a job took while being dispatched.
     *
     * @param  array  $lock
     * @param  string  $jobId
     * @param  string|null  $job
     * @param  string|null  $connection
     * @param  string|null  $queue
     * @param  bool  $linked
     * @return void
     */
    public function putUnique(array $lock, $jobId, $job, $connection, $queue, $linked)
    {
        if (! CacheLocks::isDefaultStore($lock['store'] ?? null)) {
            return;
        }

        $this->put([
            'kind' => 'unique',
            'key' => $lock['key'],
            'owner' => $lock['owner'],
            'job' => $job,
            'unique_id' => UniqueLockDetails::displayId($lock),
            'job_id' => $jobId,
            'connection' => $connection,
            'queue' => $queue,
            'held_since' => $lock['at'] ?? Carbon::now()->getTimestamp(),
            'expires_at' => ($lock['for'] ?? 0) > 0 ? ($lock['at'] ?? Carbon::now()->getTimestamp()) + $lock['for'] : null,
            'until_processing' => (bool) ($lock['until_processing'] ?? false),
            'linked' => (bool) $linked,
        ]);
    }

    /**
     * Add the given lock to the index, replacing the entry of the same key.
     *
     * @param  array  $entry
     * @return void
     */
    public function put(array $entry)
    {
        // Locks that never expire are dropped last, newest first, since the oldest are the likeliest to be stranded...
        $score = $entry['expires_at'] ?? 20000000000 - $entry['held_since'];

        $this->write(function ($redis) use ($entry, $score) {
            $redis->eval(
                LuaScripts::putLockIndexEntry(), 2, 'lock_index', 'lock_index_entries',
                $entry['key'], $score, json_encode($entry), static::MAX_ENTRIES
            );
        });
    }

    /**
     * Remove the given lock from the index, only if it was recorded for the given owner.
     *
     * @param  string  $key
     * @param  string|null  $owner
     * @return void
     */
    public function forget($key, $owner = null)
    {
        $this->write(function ($redis) use ($key, $owner) {
            $redis->eval(
                LuaScripts::forgetLockIndexEntry(), 2, 'lock_index', 'lock_index_entries', $key, (string) $owner
            );
        });
    }

    /**
     * Find the recorded entry of the given lock.
     *
     * @param  string  $key
     * @return array|null
     */
    public function find($key)
    {
        if (! $this->enabled()) {
            return null;
        }

        $entry = json_decode((string) $this->connection()->hget('lock_index_entries', $key), true);

        return is_array($entry) ? $entry : null;
    }

    /**
     * Get the locks in the index that are still held, each with its state, flagged locks first.
     *
     * Locks that are no longer held, e.g. after an expiry, a release, or a cache clear, are removed.
     *
     * @return array
     */
    public function inspect()
    {
        if (! $this->enabled()) {
            return [];
        }

        $entries = collect($this->connection()->hgetall('lock_index_entries') ?: [])
            ->map(fn ($entry) => json_decode($entry, true))
            ->filter(fn ($entry) => is_array($entry) && isset($entry['key']))
            ->values();

        $jobs = $this->jobs($entries->pluck('job_id')->all());

        return $entries->map(function ($entry) use ($jobs) {
            $state = $this->state($entry, $jobs[$entry['job_id'] ?? ''] ?? null);

            return $state === null ? null : array_merge($entry, [
                'state' => $state,
                'flagged' => $state !== 'held',
            ]);
        })->filter()->sortBy([
            fn ($a, $b) => $b['flagged'] <=> $a['flagged'],
            fn ($a, $b) => $a['held_since'] <=> $b['held_since'],
        ])->values()->all();
    }

    /**
     * Check a batch of locks against the cache, removing the ones that are no longer held.
     *
     * Returns the position of the next batch, which is 0 once the end of the index was reached.
     *
     * @param  int  $offset
     * @param  int  $count
     * @return int
     */
    public function verify($offset = 0, $count = 100)
    {
        if (! $this->enabled()) {
            return 0;
        }

        $keys = $this->connection()->zrange('lock_index', $offset, $offset + $count - 1) ?: [];

        $removed = 0;

        foreach ($keys as $key) {
            $entry = $this->find($key);

            try {
                $released = $entry === null || $this->holder($entry) === null;
            } catch (Throwable) {
                continue;
            }

            if ($released) {
                $this->forget($key, $entry['owner'] ?? null);

                $removed++;
            }
        }

        // Removed locks no longer take up a position, so the next batch starts earlier...
        return count($keys) < $count ? 0 : $offset + $count - $removed;
    }

    /**
     * Get the state of the given lock, or null when it is no longer held.
     *
     * @param  array  $entry
     * @param  array|null  $job
     * @return string|null
     */
    protected function state(array $entry, $job)
    {
        try {
            $holder = $this->holder($entry);
        } catch (Throwable) {
            return 'unverified';
        }

        if ($holder === null) {
            $this->forget($entry['key'], $entry['owner'] ?? null);

            return null;
        }

        if ($holder !== ($entry['owner'] ?? null)) {
            return 'foreign_owner';
        }

        $now = Carbon::now()->getTimestamp();

        if (! ($entry['linked'] ?? true)) {
            return $entry['held_since'] <= $now - static::UNLINKED_AFTER ? 'unlinked' : 'held';
        }

        if ($job === null) {
            return 'job_missing';
        }

        // An overlap lock is only held while its job runs, so a job that is no longer running strands it...
        if (($entry['kind'] ?? 'unique') === 'overlap') {
            return $job['status'] === 'reserved' ? 'held' : 'stranded';
        }

        if (in_array($job['status'], ['completed', 'failed'])) {
            return 'stranded';
        }

        if (($entry['until_processing'] ?? false) && $job['status'] === 'reserved' &&
            (float) $job['reserved_at'] <= $now - static::STARTED_AFTER) {
            return 'stranded';
        }

        return 'held';
    }

    /**
     * Get the owner currently holding the given lock.
     *
     * @param  array  $entry
     * @return string|null
     *
     * @throws \RuntimeException
     */
    protected function holder(array $entry)
    {
        if (! CacheLocks::isDefaultStore($entry['store'] ?? null)) {
            throw new RuntimeException('Only locks in the default cache store are verified.');
        }

        return CacheLocks::owner(CacheLocks::store(), $entry['key']);
    }

    /**
     * Get the status of the given jobs, keyed by ID.
     *
     * @param  array  $ids
     * @return array
     */
    protected function jobs(array $ids)
    {
        $ids = array_values(array_unique(array_filter($ids, 'is_string')));

        if (empty($ids)) {
            return [];
        }

        $results = $this->pipeline(function ($pipe) use ($ids) {
            foreach ($ids as $id) {
                $pipe->hmget($id, ['status', 'reserved_at']);
            }
        });

        $jobs = [];

        foreach (array_values($results) as $index => $result) {
            $result = is_array($result) ? array_values($result) : [];

            if (isset($result[0]) && $result[0] !== false) {
                $jobs[$ids[$index]] = ['status' => $result[0], 'reserved_at' => $result[1] ?? null];
            }
        }

        return $jobs;
    }
}
