<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Listeners\VerifyLockIndex;
use Laravel\Horizon\Locks\InsightRepository;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\LockStats;
use Laravel\Horizon\Locks\SkipTrackingCache;
use Laravel\Horizon\Locks\UniqueLockDetails;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\Feature\Concerns\InteractsWithUniqueLocks;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;
use RuntimeException;

class LockInsightsTest extends IntegrationTest
{
    use CapturesJobLogs, InteractsWithUniqueLocks;

    protected function setUp(): void
    {
        parent::setUp();

        InsightRepository::resumeWrites();
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);
    }

    public function test_dispatched_unique_lock_is_held()
    {
        $this->requireUniqueLockOwners();

        Jobs\UniqueJob::dispatch('a');

        $locks = $this->locks();

        $this->assertCount(1, $locks);
        $this->assertSame('held', $locks[0]['state']);
        $this->assertFalse($locks[0]['flagged']);
        $this->assertSame('unique', $locks[0]['kind']);
        $this->assertSame($this->key('a'), $locks[0]['key']);
        $this->assertSame(Jobs\UniqueJob::class, $locks[0]['job']);
        $this->assertSame('a', $locks[0]['unique_id']);
        $this->assertSame('default', $locks[0]['queue']);
        $this->assertNull($locks[0]['expires_at']);
        $this->assertSame([$locks[0]['job_id']], app(JobRepository::class)->getPending()->pluck('id')->all());
        $this->assertTrue(Cache::restoreLock($this->key('a'), $locks[0]['owner'])->isOwnedByCurrentProcess());
    }

    public function test_lock_is_removed_once_the_job_released_it()
    {
        Jobs\UniqueJob::dispatch('a');

        $this->work();

        $this->assertSame(0, Redis::connection('horizon')->hlen('lock_index_entries'));
    }

    public function test_lock_that_is_no_longer_in_the_cache_drops_out()
    {
        Jobs\UniqueJob::dispatch('a');

        Cache::lock($this->key('a'))->forceRelease();

        $this->assertSame([], $this->locks());
        $this->assertSame(0, Redis::connection('horizon')->hlen('lock_index_entries'));
    }

    public function test_lock_of_a_failed_job_is_stranded()
    {
        $this->requireUniqueLockOwners();

        config(['horizon.release_stranded_unique_locks' => false]);

        Jobs\UniqueUntilProcessingJob::dispatch('a');

        $this->travel(120)->seconds();
        $this->work();

        $this->assertSame('stranded', $this->locks()[0]['state']);
        $this->assertTrue($this->locks()[0]['flagged']);
    }

    public function test_lock_of_a_started_job_that_is_unique_until_processing_is_stranded()
    {
        $this->requireUniqueLockOwners();

        Jobs\UniqueUntilProcessingJob::dispatch('a');

        Queue::connection('redis')->pop('default');

        $this->assertSame('held', $this->locks()[0]['state']);

        $this->travel(61)->seconds();

        $this->assertSame('stranded', $this->locks()[0]['state']);
    }

    public function test_lock_of_a_job_horizon_no_longer_stores_is_flagged()
    {
        $this->requireUniqueLockOwners();

        Jobs\UniqueJob::dispatch('a');

        app(JobRepository::class)->deleteWaiting($this->locks()[0]['job_id']);

        $this->assertSame('job_missing', $this->locks()[0]['state']);
    }

    public function test_lock_whose_job_was_never_queued_is_flagged_after_ten_minutes()
    {
        Cache::lock($this->key('a'), 0, 'owner')->get();

        app(LockIndex::class)->putUnique([
            'key' => $this->key('a'), 'id' => 'a', 'owner' => 'owner', 'store' => null, 'for' => 0, 'at' => Carbon::now()->getTimestamp(),
        ], 'never-queued', Jobs\UniqueJob::class, 'redis', 'default', false);

        $this->assertSame('held', $this->locks()[0]['state']);

        $this->travel(601)->seconds();

        $this->assertSame('unlinked', $this->locks()[0]['state']);
    }

    public function test_lock_held_by_another_owner_is_flagged()
    {
        $this->requireUniqueLockOwners();

        Jobs\UniqueJob::dispatch('a');

        Cache::lock($this->key('a'))->forceRelease();
        Cache::lock($this->key('a'), 0, 'someone-else')->get();

        $this->assertSame('foreign_owner', $this->locks()[0]['state']);
    }

    public function test_lock_that_can_not_be_checked_is_unverified()
    {
        app(LockIndex::class)->put([
            'kind' => 'unique', 'key' => 'elsewhere', 'owner' => 'owner', 'store' => 'file',
            'held_since' => Carbon::now()->getTimestamp(), 'expires_at' => null, 'job_id' => 'job',
        ]);

        $this->assertSame('unverified', $this->locks()[0]['state']);
    }

    public function test_index_drops_the_locks_that_expire_soonest_when_full()
    {
        $index = app(LockIndex::class);

        for ($i = 1; $i <= LockIndex::MAX_ENTRIES; $i++) {
            $index->put(['key' => "lock-{$i}", 'owner' => 'owner', 'held_since' => 1, 'expires_at' => 2000000000 + $i]);
        }

        $index->put(['key' => 'never', 'owner' => 'owner', 'held_since' => 1, 'expires_at' => null]);
        $index->put(['key' => 'soonest', 'owner' => 'owner', 'held_since' => 1, 'expires_at' => 1900000000]);

        $redis = Redis::connection('horizon');

        $this->assertSame(LockIndex::MAX_ENTRIES, $redis->zcard('lock_index'));
        $this->assertSame(LockIndex::MAX_ENTRIES, $redis->hlen('lock_index_entries'));
        $this->assertNull($index->find('lock-1'));
        $this->assertNull($index->find('soonest'));
        $this->assertNotNull($index->find('never'));
        $this->assertNotNull($index->find('lock-2'));
    }

    public function test_master_loop_drops_released_locks_in_batches()
    {
        $index = app(LockIndex::class);

        for ($i = 1; $i <= 150; $i++) {
            $index->put(['key' => "lock-{$i}", 'owner' => 'owner', 'held_since' => 1, 'expires_at' => 2000000000 + $i]);
        }

        Cache::lock('lock-150', 0, 'owner')->get();

        $listener = app(VerifyLockIndex::class);
        $event = new MasterSupervisorLooped(Mockery::mock(MasterSupervisor::class));

        $listener->handle($event);
        $this->assertSame(50, Redis::connection('horizon')->hlen('lock_index_entries'));

        $listener->handle($event);
        $this->assertSame(50, Redis::connection('horizon')->hlen('lock_index_entries'));

        $this->travel(61)->seconds();
        $listener->handle($event);

        $this->assertSame(['lock-150'], Redis::connection('horizon')->hkeys('lock_index_entries'));
    }

    public function test_skipped_dispatches_are_counted_and_logged()
    {
        if (! class_exists('Illuminate\Queue\Events\UniqueJobSkipped')) {
            $this->markTestSkipped('Requires Laravel 13.25 or newer.');
        }

        Jobs\UniqueJob::dispatch('a');
        Jobs\UniqueJob::dispatch('a');

        $stats = app(LockStats::class);

        $this->assertSame(['skipped|'.Jobs\UniqueJob::class => 1], $stats->totals());
        $this->assertSame('a', $stats->recentSkipped()[0]['unique_id']);
        $this->assertSame(Jobs\UniqueJob::class, $stats->recentSkipped()[0]['job']);

        $record = $this->recordFor('unique_lock.discarded');

        $this->assertSame('warning', $record['level']);
        $this->assertSame(substr(hash('sha256', $this->key('a')), 0, 12), $record['context']['lock_hash']);
        $this->assertSame($this->locks()[0]['job_id'], $record['context']['held_by_job_id']);
    }

    public function test_refused_locks_are_counted_through_the_cache_wrapper()
    {
        Cache::lock($this->key('a'), 0, 'owner')->get();

        $cache = new SkipTrackingCache(Cache::store(), new Jobs\UniqueJob('a'));

        $this->assertFalse($cache->lock($this->key('a'))->get());
        $this->assertTrue($cache->lock($this->key('b'))->get());

        $this->assertSame(['skipped|'.Jobs\UniqueJob::class => 1], app(LockStats::class)->totals());
    }

    public function test_skipped_dispatches_are_counted_in_ten_minute_buckets_kept_for_a_day()
    {
        $stats = app(LockStats::class);

        $stats->recordSkipped('App\Jobs\Sync', 'a', 'key');
        $this->travel(10)->minutes();
        $stats->recordSkipped('App\Jobs\Sync', 'b', 'key');

        $this->assertSame(['skipped|App\Jobs\Sync' => 2], $stats->totals());
        $this->assertSame(2, count(Redis::connection('horizon')->keys('*lock_stats:*')));

        $ttl = Redis::connection('horizon')->ttl('lock_stats:'.(intdiv(Carbon::now()->getTimestamp(), 600) * 600));

        $this->assertGreaterThan(86400, $ttl);
        $this->assertLessThanOrEqual(90000, $ttl);

        $this->travel(24)->hours();

        $this->assertSame(['skipped|App\Jobs\Sync' => 1], $stats->totals());
    }

    public function test_a_failed_write_does_not_break_the_dispatch_and_pauses_writes()
    {
        $this->requireUniqueLockOwners();

        $connection = Mockery::mock();
        $connection->shouldReceive('eval')->once()->andThrow(new RuntimeException('Redis is down'));

        $redis = Mockery::mock(RedisFactory::class);
        $redis->shouldReceive('connection')->with('horizon')->once()->andReturn($connection);

        $this->app->instance(LockIndex::class, new LockIndex($redis));

        Jobs\UniqueJob::dispatch('a');
        Jobs\UniqueJob::dispatch('b');

        $this->assertSame(2, app(JobRepository::class)->countPending());
        $this->assertSame('lock_insights.write_failed', $this->recordFor('lock_insights.write_failed')['event']);
    }

    public function test_nothing_is_stored_when_lock_insights_are_disabled()
    {
        config(['horizon.lock_insights' => false]);

        Jobs\UniqueJob::dispatch('a');
        Jobs\UniqueJob::dispatch('a');

        $this->assertSame([], $this->locks());
        $this->assertSame([], Redis::connection('horizon')->keys('*lock_*'));
    }

    protected function locks()
    {
        return app(LockIndex::class)->inspect();
    }

    protected function key($id)
    {
        return app(UniqueLockDetails::class)->key(new Jobs\UniqueJob($id));
    }
}
