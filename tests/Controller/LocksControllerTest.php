<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Locks\CacheLocks;
use Laravel\Horizon\Locks\InsightRepository;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\LockStats;
use Laravel\Horizon\Locks\UniqueLockDetails;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\Feature\Concerns\InteractsWithUniqueLocks;
use Laravel\Horizon\Tests\Feature\Jobs\MiddlewareJob;
use Laravel\Horizon\Tests\Feature\Jobs\UniqueJob;
use Laravel\Horizon\Tests\Feature\Jobs\UniqueUntilProcessingJob;

class LocksControllerTest extends ControllerTest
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

    public function test_held_locks_are_listed_flagged_first_with_recent_skips()
    {
        $this->requireUniqueLockOwners();

        UniqueJob::dispatch('held');
        UniqueJob::dispatch('missing');
        UniqueJob::dispatch('held');

        app(JobRepository::class)->deleteWaiting($this->lock('missing')['job_id']);

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/locks/unique')->assertOk();

        $this->assertTrue($response->json('enabled'));
        $this->assertSame(['missing', 'held'], array_column($response->json('locks'), 'unique_id'));
        $this->assertSame(['job_missing', 'held'], array_column($response->json('locks'), 'state'));
        $this->assertSame(['unique', 'unique'], array_column($response->json('locks'), 'kind'));
        $this->assertSame(['held' => 2, 'flagged' => 1], $response->json('counts'));

        if (class_exists('Illuminate\Queue\Events\UniqueJobSkipped')) {
            $this->assertSame('held', $response->json('skipped.0.unique_id'));
        }

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/locks/unique?flagged=1')
            ->assertOk()
            ->assertJsonCount(1, 'locks')
            ->assertJsonPath('locks.0.unique_id', 'missing');

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/locks/unique?limit=1')
            ->assertOk()
            ->assertJsonCount(1, 'locks');
    }

    public function test_the_limit_must_be_between_1_and_500()
    {
        $this->actingAs(new Fakes\User)->getJson('/horizon/api/locks/unique?limit=0')->assertStatus(422);
        $this->actingAs(new Fakes\User)->getJson('/horizon/api/locks/unique?limit=501')->assertStatus(422);
    }

    public function test_nothing_is_listed_when_lock_insights_are_disabled()
    {
        UniqueJob::dispatch('held');

        config(['horizon.lock_insights' => false]);

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/locks/unique')
            ->assertOk()
            ->assertJson(['enabled' => false, 'locks' => [], 'skipped' => []]);

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/locks/limits')
            ->assertOk()
            ->assertJson(['enabled' => false, 'limits' => [], 'discard_groups' => [], 'debounces' => []]);
    }

    public function test_a_held_lock_can_be_released_by_its_owner()
    {
        $this->requireUniqueLockOwners();

        UniqueJob::dispatch('held');

        $lock = $this->lock('held');

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/locks/unique', ['key' => $lock['key'], 'owner' => $lock['owner']])
            ->assertOk()
            ->assertExactJson(['released' => true]);

        $this->assertNull($this->currentOwner($lock['key']));
        $this->assertNull(app(LockIndex::class)->find($lock['key']));

        $record = $this->recordFor('unique_lock.released_from_dashboard');

        $this->assertSame(substr(hash('sha256', $lock['key']), 0, 12), $record['context']['lock_hash']);
        $this->assertSame($lock['job_id'], $record['context']['job_id']);
    }

    public function test_a_lock_that_is_no_longer_held_is_reported()
    {
        $this->requireUniqueLockOwners();

        UniqueJob::dispatch('held');

        $lock = $this->lock('held');

        Cache::lock($lock['key'])->forceRelease();

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/locks/unique', ['key' => $lock['key'], 'owner' => $lock['owner']])
            ->assertOk()
            ->assertExactJson(['released' => false, 'reason' => 'not_held']);
    }

    public function test_only_locks_in_the_index_can_be_released()
    {
        Cache::lock('laravel_unique_job:anything', 0, 'owner')->get();

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/locks/unique', ['key' => 'laravel_unique_job:anything', 'owner' => 'owner'])
            ->assertNotFound();

        $this->assertSame('owner', $this->currentOwner('laravel_unique_job:anything'));
    }

    public function test_a_lock_held_by_another_owner_is_not_released()
    {
        $this->requireUniqueLockOwners();

        UniqueJob::dispatch('held');

        $lock = $this->lock('held');

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/locks/unique', ['key' => $lock['key'], 'owner' => 'someone-else'])
            ->assertStatus(409);

        $this->assertSame($lock['owner'], $this->currentOwner($lock['key']));
    }

    public function test_a_lock_in_another_store_is_not_released()
    {
        app(LockIndex::class)->put([
            'kind' => 'unique', 'key' => 'elsewhere', 'owner' => 'owner', 'store' => 'file',
            'held_since' => Carbon::now()->getTimestamp(), 'expires_at' => null, 'job_id' => 'job',
        ]);

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/locks/unique', ['key' => 'elsewhere', 'owner' => 'owner'])
            ->assertStatus(409);
    }

    public function test_only_unique_and_overlap_locks_with_an_owner_can_be_released()
    {
        app(LockIndex::class)->put([
            'kind' => 'debounce', 'key' => 'other-kind', 'owner' => 'owner',
            'held_since' => Carbon::now()->getTimestamp(), 'expires_at' => null,
        ]);

        app(LockIndex::class)->put([
            'kind' => 'unique', 'key' => 'no-owner', 'owner' => null,
            'held_since' => Carbon::now()->getTimestamp(), 'expires_at' => null,
        ]);

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/locks/unique', ['key' => 'other-kind', 'owner' => 'owner'])
            ->assertStatus(422);

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/locks/unique', ['key' => 'no-owner', 'owner' => 'owner'])
            ->assertStatus(422);

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/locks/unique', ['key' => 'other-kind'])
            ->assertStatus(422);
    }

    public function test_an_overlap_lock_can_be_released()
    {
        $this->putOverlapLock('overlap-key', 'worker-owner', Carbon::now()->getTimestamp());

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/locks/unique', ['key' => 'overlap-key', 'owner' => 'worker-owner'])
            ->assertOk()
            ->assertExactJson(['released' => true]);

        $this->assertNotNull($this->recordFor('overlap_lock.released_from_dashboard'));
    }

    public function test_selected_locks_are_released_together()
    {
        $this->putOverlapLock('first', 'owner-1', Carbon::now()->getTimestamp());
        $this->putOverlapLock('second', 'owner-2', Carbon::now()->getTimestamp());
        $this->putOverlapLock('not-selected', 'owner-3', Carbon::now()->getTimestamp());

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/locks/release', ['locks' => [
                ['key' => 'first', 'owner' => 'owner-1'],
                ['key' => 'second', 'owner' => 'owner-2'],
            ]])
            ->assertOk()
            ->assertExactJson(['released' => 2, 'skipped' => 0]);

        $this->assertNull($this->currentOwner('first'));
        $this->assertNull($this->currentOwner('second'));
        $this->assertSame('owner-3', $this->currentOwner('not-selected'));

        $this->assertNull(app(LockIndex::class)->find('first'));
        $this->assertNull(app(LockIndex::class)->find('second'));

        $this->assertSame(
            [CacheLocks::hash('first'), CacheLocks::hash('second')],
            collect($this->records())->where('event', 'overlap_lock.released_from_dashboard')->pluck('context.lock_hash')->all()
        );
    }

    public function test_selected_locks_are_only_released_while_the_selected_owner_holds_them()
    {
        $this->putOverlapLock('held', 'owner', Carbon::now()->getTimestamp());

        $this->putOverlapLock('expired', 'owner', Carbon::now()->getTimestamp());
        Cache::lock('expired')->forceRelease();

        $this->putOverlapLock('taken-over', 'newer-owner', Carbon::now()->getTimestamp());

        Cache::lock('not-in-the-index', 0, 'owner')->get();

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/locks/release', ['locks' => [
                ['key' => 'expired', 'owner' => 'owner'],
                ['key' => 'taken-over', 'owner' => 'owner'],
                ['key' => 'not-in-the-index', 'owner' => 'owner'],
                ['key' => 'held', 'owner' => 'owner'],
            ]])
            ->assertOk()
            ->assertExactJson(['released' => 1, 'skipped' => 3]);

        $this->assertNull($this->currentOwner('held'));
        $this->assertSame('newer-owner', $this->currentOwner('taken-over'));
        $this->assertSame('owner', $this->currentOwner('not-in-the-index'));
    }

    public function test_nothing_is_released_when_the_selection_is_invalid()
    {
        $this->putOverlapLock('held', 'owner', Carbon::now()->getTimestamp());

        $held = ['key' => 'held', 'owner' => 'owner'];

        foreach ([[], array_fill(0, 501, $held), [$held, ['key' => 'no-owner']], [$held, 'not-a-lock']] as $locks) {
            $this->actingAs(new Fakes\User)
                ->postJson('/horizon/api/locks/release', ['locks' => $locks])
                ->assertStatus(422);
        }

        $this->assertSame('owner', $this->currentOwner('held'));
    }

    public function test_stranded_locks_are_released_in_bulk()
    {
        $this->requireUniqueLockOwners();

        config(['horizon.release_stranded_unique_locks' => false]);

        UniqueUntilProcessingJob::dispatch('stranded');
        $this->travel(120)->seconds();
        $this->work();

        UniqueJob::dispatch('held');
        UniqueJob::dispatch('missing');
        app(JobRepository::class)->deleteWaiting($this->lock('missing')['job_id']);

        $this->putOverlapLock('young-overlap', 'owner-1', Carbon::now()->getTimestamp() - 10);
        $this->putOverlapLock('old-overlap', 'owner-2', Carbon::now()->getTimestamp() - 100);

        $response = $this->actingAs(new Fakes\User)->postJson('/horizon/api/locks/release-stranded')->assertOk();

        $this->assertSame(3, $response->json('released'));
        $this->assertSame(1, $response->json('skipped'));
        $this->assertNull($this->currentOwner(app(UniqueLockDetails::class)->key(new UniqueUntilProcessingJob('stranded'))));
        $this->assertNull($this->currentOwner(app(UniqueLockDetails::class)->key(new UniqueJob('missing'))));
        $this->assertNull($this->currentOwner('old-overlap'));
        $this->assertSame('owner-1', $this->currentOwner('young-overlap'));
        $this->assertNotNull($this->currentOwner(app(UniqueLockDetails::class)->key(new UniqueJob('held'))));
    }

    public function test_stranded_locks_can_be_released_from_the_command()
    {
        $this->requireUniqueLockOwners();

        UniqueJob::dispatch('missing');
        app(JobRepository::class)->deleteWaiting($this->lock('missing')['job_id']);

        $key = app(UniqueLockDetails::class)->key(new UniqueJob('missing'));

        $this->artisan('horizon:release-stranded-locks', ['--dry-run' => true])
            ->expectsOutputToContain('1 stranded lock would be released.')
            ->assertExitCode(0);

        $this->assertNotNull($this->currentOwner($key));

        $this->artisan('horizon:release-stranded-locks')
            ->expectsOutputToContain('1 stranded lock released.')
            ->assertExitCode(0);

        $this->assertNull($this->currentOwner($key));
    }

    public function test_limits_are_summarized()
    {
        RateLimiter::for('test', fn () => Limit::perMinute(1));

        Queue::push(new MiddlewareJob('rate_limited'));
        Queue::push(new MiddlewareJob('rate_limited'));
        Queue::push(new MiddlewareJob('throttle', true));

        $this->work(3);

        app(LockStats::class)->recordSkipped(UniqueJob::class, 'a', 'key');

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/locks/limits')->assertOk();

        $this->assertTrue($response->json('enabled'));
        $this->assertSame(['rate_limited', 'throttle'], array_column($response->json('limits'), 'type'));
        $this->assertSame([['job' => UniqueJob::class, 'count' => 1]], $response->json('discard_groups'));
        $this->assertSame(['skipped' => 1, 'held_back' => 2, 'dropped' => 0, 'throttled_exceptions' => 1], $response->json('summary'));
        $this->assertIsArray($response->json('debounces'));
    }

    protected function lock($uniqueId)
    {
        return app(LockIndex::class)->find(app(UniqueLockDetails::class)->key(new UniqueJob($uniqueId)));
    }

    protected function putOverlapLock($key, $owner, $heldSince)
    {
        Cache::lock($key, 0, $owner)->get();

        app(LockIndex::class)->put([
            'kind' => 'overlap', 'key' => $key, 'owner' => $owner, 'job' => MiddlewareJob::class,
            'unique_id' => 'shared', 'job_id' => 'gone', 'connection' => 'redis', 'queue' => 'default',
            'held_since' => $heldSince, 'expires_at' => null, 'until_processing' => false, 'linked' => true,
        ]);
    }

    protected function currentOwner($key)
    {
        $lock = Cache::lock($key);

        return (fn () => $this->getCurrentOwner())->call($lock);
    }
}
