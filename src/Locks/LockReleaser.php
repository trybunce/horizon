<?php

namespace Laravel\Horizon\Locks;

use Illuminate\Support\Carbon;
use Laravel\Horizon\JobLogger;

class LockReleaser
{
    /**
     * The lock index instance.
     *
     * @var \Laravel\Horizon\Locks\LockIndex
     */
    public $index;

    /**
     * The job logger instance.
     *
     * @var \Laravel\Horizon\JobLogger
     */
    public $logger;

    /**
     * Create a new lock releaser instance.
     *
     * @param  \Laravel\Horizon\Locks\LockIndex  $index
     * @param  \Laravel\Horizon\JobLogger  $logger
     * @return void
     */
    public function __construct(LockIndex $index, JobLogger $logger)
    {
        $this->index = $index;
        $this->logger = $logger;
    }

    /**
     * Release the given lock from the index, but only if the given owner still holds it.
     *
     * @param  array  $entry
     * @param  string  $owner
     * @param  string  $source
     * @param  mixed  $user
     * @return bool
     */
    public function release(array $entry, $owner, $source = 'dashboard', $user = null)
    {
        if (! CacheLocks::release(CacheLocks::store(), $entry['key'], $owner)) {
            return false;
        }

        $this->index->forget($entry['key'], $owner);

        $kind = ($entry['kind'] ?? 'unique') === 'overlap' ? 'overlap' : 'unique';

        $hash = CacheLocks::hash($entry['key']);

        $this->logger->log('info', ucfirst($kind)." lock [lock:{$hash}] of ".($entry['job'] ?? 'an unknown job')." was released from the {$source}", [
            'event' => "{$kind}_lock.released_from_dashboard",
            'job' => $entry['job'] ?? null,
            'lock_hash' => $hash,
            'job_id' => $entry['job_id'] ?? null,
            'state' => $entry['state'] ?? null,
            'source' => $source,
            'user' => $user,
        ]);

        return true;
    }

    /**
     * Release the lock of the given key, but only if it is in the index and the given owner still holds it.
     *
     * Returns "released", or the reason the lock was left alone.
     *
     * @param  string  $key
     * @param  string  $owner
     * @param  string  $source
     * @param  mixed  $user
     * @return string
     */
    public function releaseHeldBy($key, $owner, $source = 'dashboard', $user = null)
    {
        if (! $entry = $this->index->find($key)) {
            return 'not_indexed';
        }

        if (! in_array($entry['kind'] ?? null, ['unique', 'overlap']) || empty($entry['owner'])) {
            return 'not_releasable';
        }

        if (! CacheLocks::isDefaultStore($entry['store'] ?? null)) {
            return 'other_store';
        }

        $holder = CacheLocks::owner(CacheLocks::store(), $entry['key']);

        if ($holder === null) {
            $this->index->forget($entry['key'], $entry['owner']);

            return 'not_held';
        }

        if ($holder !== $owner) {
            return 'other_owner';
        }

        return $this->release($entry, $holder, $source, $user) ? 'released' : 'not_held';
    }

    /**
     * Release the locks whose job is done or no longer stored by Horizon.
     *
     * Overlap locks younger than the "retry_after" of their connection are skipped, as their job may still run.
     *
     * @param  bool  $dryRun
     * @param  string  $source
     * @param  mixed  $user
     * @return array
     */
    public function releaseStranded($dryRun = false, $source = 'dashboard', $user = null)
    {
        $released = [];
        $skipped = [];

        foreach ($this->index->inspect() as $entry) {
            if (! in_array($entry['state'], ['stranded', 'job_missing'])) {
                continue;
            }

            $summary = array_intersect_key($entry, array_flip(['kind', 'key', 'job', 'unique_id', 'job_id', 'state']))
                + ['lock_hash' => CacheLocks::hash($entry['key'])];

            if ($entry['kind'] === 'overlap' && $entry['held_since'] > Carbon::now()->getTimestamp() - $this->retryAfter($entry)) {
                $skipped[] = $summary + ['reason' => 'within_retry_after'];
            } elseif ($dryRun || $this->release($entry, $entry['owner'], $source, $user)) {
                $released[] = $summary;
            } else {
                $skipped[] = $summary + ['reason' => 'not_held'];
            }
        }

        return [
            'dry_run' => (bool) $dryRun,
            'released' => count($released),
            'skipped' => count($skipped),
            'locks' => $released,
            'skipped_locks' => $skipped,
        ];
    }

    /**
     * Get the "retry_after" seconds of the connection of the given lock's job.
     *
     * @param  array  $entry
     * @return int
     */
    protected function retryAfter(array $entry)
    {
        return (int) config('queue.connections.'.($entry['connection'] ?? '').'.retry_after', 90);
    }
}
