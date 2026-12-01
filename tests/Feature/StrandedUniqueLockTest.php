<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Locks\UniqueLockDetails;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\Feature\Concerns\InteractsWithUniqueLocks;
use Laravel\Horizon\Tests\IntegrationTest;

class StrandedUniqueLockTest extends IntegrationTest
{
    use CapturesJobLogs, InteractsWithUniqueLocks;

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);

        Jobs\UniqueUntilProcessingJob::$handled = 0;
    }

    public function test_lock_is_released_when_the_job_fails_before_it_runs()
    {
        $this->requireUniqueLockOwners();

        Jobs\UniqueUntilProcessingJob::dispatch('a');

        $this->travel(120)->seconds();
        $this->work();

        $this->assertSame(0, Jobs\UniqueUntilProcessingJob::$handled);
        $this->assertSame(1, $this->failedJobs());
        $this->assertFalse($this->lockIsHeld($this->key('a')));

        $record = $this->recordFor('unique_lock.released_after_failure');

        $this->assertSame('info', $record['level']);
        $this->assertSame(substr(hash('sha256', $this->key('a')), 0, 12), $record['context']['lock_hash']);
        $this->assertNull($this->recordFor('unique_lock.stranded'));
    }

    public function test_lock_of_a_newer_dispatch_is_left_alone()
    {
        $this->requireUniqueLockOwners();

        Jobs\UniqueUntilProcessingJob::dispatch('a');

        Cache::lock($this->key('a'))->forceRelease();
        Cache::lock($this->key('a'), 0, 'newer-owner')->get();

        $this->travel(120)->seconds();
        $this->work();

        $this->assertTrue(Cache::restoreLock($this->key('a'), 'newer-owner')->isOwnedByCurrentProcess());
        $this->assertNull($this->recordFor('unique_lock.released_after_failure'));
        $this->assertNull($this->recordFor('unique_lock.stranded'));
    }

    public function test_expired_lock_is_left_alone()
    {
        config(['cache.default' => 'redis']);

        Jobs\UniqueUntilProcessingJob::dispatch('expiring', 1);

        $this->assertNotNull($this->currentOwner($this->key('expiring')));

        usleep(1100000);

        $this->travel(120)->seconds();
        $this->work();

        $this->assertSame(1, $this->failedJobs());
        $this->assertNull($this->currentOwner($this->key('expiring')));
        $this->assertNull($this->recordFor('unique_lock.released_after_failure'));
        $this->assertNull($this->recordFor('unique_lock.stranded'));
    }

    public function test_lock_is_kept_and_reported_when_releasing_is_disabled()
    {
        $this->requireUniqueLockOwners();

        config(['horizon.release_stranded_unique_locks' => false]);

        Jobs\UniqueUntilProcessingJob::dispatch('a');

        $this->travel(120)->seconds();
        $this->work();

        $this->assertTrue($this->lockIsHeld($this->key('a')));
        $this->assertNull($this->recordFor('unique_lock.released_after_failure'));

        $record = $this->recordFor('unique_lock.stranded');

        $this->assertSame('warning', $record['level']);
        $this->assertSame('disabled', $record['context']['detail']);
    }

    public function test_lock_owner_is_read_from_the_cache_when_the_job_does_not_carry_it()
    {
        $this->requireUniqueLockOwners();

        Jobs\UnqueueableUniqueJob::dispatch();

        $key = app(UniqueLockDetails::class)->key(new Jobs\UnqueueableUniqueJob);

        $this->travel(120)->seconds();
        $this->work();

        $this->assertFalse($this->lockIsHeld($key));
        $this->assertNotNull($this->recordFor('unique_lock.released_after_failure'));
    }

    public function test_lock_of_a_job_that_did_not_take_it_is_reported_without_an_owner()
    {
        Cache::lock($this->key('a'), 0, 'someone-else')->get();

        Queue::push(new Jobs\UniqueUntilProcessingJob('a'));

        $this->travel(120)->seconds();
        $this->work();

        $this->assertTrue($this->lockIsHeld($this->key('a')));
        $this->assertSame('no_owner', $this->recordFor('unique_lock.stranded')['context']['detail']);
    }

    public function test_job_that_runs_releases_its_lock_as_usual()
    {
        Jobs\UniqueUntilProcessingJob::dispatch('a');

        $this->work();

        $this->assertSame(1, Jobs\UniqueUntilProcessingJob::$handled);
        $this->assertFalse($this->lockIsHeld($this->key('a')));
        $this->assertNull($this->recordFor('unique_lock.released_after_failure'));
    }

    protected function key($id)
    {
        return app(UniqueLockDetails::class)->key(new Jobs\UniqueUntilProcessingJob($id));
    }

    protected function lockIsHeld($key)
    {
        return $this->currentOwner($key) !== null;
    }

    protected function currentOwner($key)
    {
        $lock = Cache::lock($key);

        return (fn () => $this->getCurrentOwner())->call($lock);
    }
}
