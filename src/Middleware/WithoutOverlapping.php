<?php

namespace Laravel\Horizon\Middleware;

use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Queue\Middleware\WithoutOverlapping as BaseWithoutOverlapping;
use Illuminate\Support\Carbon;
use Laravel\Horizon\Locks\CacheLocks;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\UniqueLockDetails;

class WithoutOverlapping extends BaseWithoutOverlapping
{
    use RecordsOutcomes;

    /**
     * Process the job.
     *
     * @param  mixed  $job
     * @param  callable  $next
     * @return mixed
     */
    public function handle($job, $next)
    {
        $ran = false;

        $this->expectRelease($job, 'without_overlapping');

        $result = parent::handle($job, function ($job) use ($next, &$ran) {
            $ran = true;

            $this->forgetRelease($job);

            $owner = $this->trackLock($job);

            try {
                return $next($job);
            } finally {
                if ($owner) {
                    Container::getInstance()->make(LockIndex::class)->forget($this->getLockKey($job), $owner);
                }
            }
        });

        if (! $ran) {
            $this->recordHeldBack($job);
        }

        return $result;
    }

    /**
     * Add the lock the job now holds to the lock index.
     *
     * @param  mixed  $job
     * @return string|null
     */
    protected function trackLock($job)
    {
        $index = Container::getInstance()->make(LockIndex::class);

        if (! $index->enabled() || ! ($payload = $this->payloadOf($job))) {
            return null;
        }

        $key = $this->getLockKey($job);

        $owner = rescue(fn () => CacheLocks::owner(Container::getInstance()->make(Cache::class), $key), report: false);

        if (! $owner) {
            return null;
        }

        $now = Carbon::now()->getTimestamp();

        $index->put([
            'kind' => 'overlap',
            'key' => $key,
            'owner' => $owner,
            'job' => $this->jobName($job),
            'unique_id' => UniqueLockDetails::displayId(['id' => (string) $this->key, 'encrypted' => $job instanceof ShouldBeEncrypted]),
            'job_id' => $payload->id(),
            'connection' => $this->queueJob($job)->getConnectionName(),
            'queue' => $this->queueJob($job)->getQueue(),
            'held_since' => $now,
            'expires_at' => $this->expiresAfter > 0 ? $now + $this->expiresAfter : null,
            'until_processing' => false,
            'linked' => true,
        ]);

        return $owner;
    }

    /**
     * Record a job that could not run because another job held the lock.
     *
     * @param  mixed  $job
     * @return void
     */
    protected function recordHeldBack($job)
    {
        $outcome = $this->outcome($job);

        if ($outcome !== 'released' && $outcome !== null) {
            return;
        }

        $config = [
            'release_after' => $this->seconds($this->releaseAfter),
            'expire_after' => $this->expiresAfter ?: null,
        ];

        if ($outcome === 'released') {
            $this->countOutcome('overlap', $this->key, $job, 'released', $config);

            return;
        }

        $this->countOutcome('overlap', $this->key, $job, 'dropped', $config);

        $hash = CacheLocks::hash($this->getLockKey($job));

        $this->logDropped(
            $job, 'job.overlap_dropped',
            "was dropped because an overlapping job holds its lock [lock:{$hash}]",
            ['lock_hash' => $hash]
        );
    }
}
