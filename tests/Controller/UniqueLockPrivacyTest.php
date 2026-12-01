<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Locks\InsightRepository;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\UniqueLockDetails;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\Feature\Concerns\InteractsWithUniqueLocks;
use Laravel\Horizon\Tests\Feature\Jobs\EncryptedUniqueJob;
use Laravel\Horizon\Tests\Feature\Jobs\EncryptedUniqueUntilProcessingJob;
use Laravel\Horizon\Tests\Feature\Jobs\UniqueJob;
use Laravel\Horizon\Tests\Feature\Jobs\UniqueUntilProcessingJob;

class UniqueLockPrivacyTest extends ControllerTest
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

    public function test_encrypted_job_payload_does_not_contain_its_unique_id_or_owner()
    {
        $this->requireUniqueLockOwners();

        EncryptedUniqueJob::dispatch('jane@example.com');

        $owner = $this->owner(app(UniqueLockDetails::class)->key(new EncryptedUniqueJob('jane@example.com')));

        $id = json_decode(Redis::connection()->lindex('queues:default', 0), true)['id'];

        foreach ([Redis::connection()->lindex('queues:default', 0), Redis::connection('horizon')->hget($id, 'payload')] as $raw) {
            $payload = json_decode($raw, true);

            $this->assertIsString($payload['uniqueLock']);

            // Laravel's own hidden context carries the lock for jobs whose models are missing...
            unset($payload['illuminate:log:context']);

            $this->assertStringNotContainsString('jane@example.com', json_encode($payload));
            $this->assertStringNotContainsString($owner, json_encode($payload));
        }
    }

    public function test_plain_job_payload_keeps_a_readable_record()
    {
        $this->requireUniqueLockOwners();

        UniqueJob::dispatch('a');

        $payload = json_decode(Redis::connection()->lindex('queues:default', 0), true);

        $this->assertSame(app(UniqueLockDetails::class)->key(new UniqueJob('a')), $payload['uniqueLock']['key']);
    }

    public function test_api_payloads_have_no_unique_lock_owner_or_id()
    {
        UniqueJob::dispatch('john@example.com');
        EncryptedUniqueJob::dispatch('jane@example.com');

        // The serialized command of a plain job carries Laravel's own owner, so the encrypted job is checked for leaks...
        $owner = $this->owner(app(UniqueLockDetails::class)->key(new EncryptedUniqueJob('jane@example.com')));

        [$plain, $encrypted] = array_map(
            fn ($raw) => json_decode($raw, true)['id'], Redis::connection()->lrange('queues:default', 0, 1)
        );

        foreach ([$plain, $encrypted] as $id) {
            $detail = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/'.$id)->assertOk();

            $detail->assertJsonMissingPath('payload.uniqueLock');
            $detail->assertJsonMissingPath('payload.illuminate:log:context.hidden.laravel_unique_job_lock_owner');
            $this->assertStringNotContainsString($owner, $detail->getContent());
            $this->assertStringNotContainsString('jane@example.com', $detail->getContent());
        }

        foreach (['/horizon/api/jobs/pending', '/horizon/api/jobs/queues/default?connection=redis'] as $url) {
            $list = $this->actingAs(new Fakes\User)->getJson($url)->assertOk()->assertJsonCount(2, 'jobs');

            $list->assertJsonMissingPath('jobs.0.payload.uniqueLock');
            $list->assertJsonMissingPath('jobs.1.payload.uniqueLock');
            $this->assertStringNotContainsString($owner, $list->getContent());
            $this->assertStringNotContainsString('jane@example.com', $list->getContent());
        }
    }

    public function test_logs_have_a_lock_hash_and_no_unique_id()
    {
        $this->requireUniqueLockOwners();

        UniqueUntilProcessingJob::dispatch('jane@example.com');

        $key = app(UniqueLockDetails::class)->key(new UniqueUntilProcessingJob('jane@example.com'));

        UniqueUntilProcessingJob::dispatch('jane@example.com');

        $this->travel(120)->seconds();
        $this->work();

        UniqueJob::dispatch('john@example.com');

        $lock = app(LockIndex::class)->find(app(UniqueLockDetails::class)->key(new UniqueJob('john@example.com')));

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/locks/unique', ['key' => $lock['key'], 'owner' => $lock['owner']])
            ->assertOk();

        $released = $this->recordFor('unique_lock.released_after_failure');

        $this->assertSame(substr(hash('sha256', $key), 0, 12), $released['context']['lock_hash']);
        $this->assertSame(UniqueUntilProcessingJob::class, $released['context']['job']);
        $this->assertSame(substr(hash('sha256', $lock['key']), 0, 12), $this->recordFor('unique_lock.released_from_dashboard')['context']['lock_hash']);

        if (class_exists('Illuminate\Queue\Events\UniqueJobSkipped')) {
            $this->assertSame($released['context']['lock_hash'], $this->recordFor('unique_lock.discarded')['context']['lock_hash']);
        }

        $logged = json_encode($this->records());

        $this->assertStringNotContainsString('example.com', $logged);
        $this->assertStringNotContainsString(json_encode($key), $logged);
    }

    public function test_stranded_lock_of_an_encrypted_job_is_released()
    {
        $this->requireUniqueLockOwners();

        EncryptedUniqueUntilProcessingJob::dispatch('jane@example.com');

        $key = app(UniqueLockDetails::class)->key(new EncryptedUniqueUntilProcessingJob('jane@example.com'));

        $this->assertNotNull($this->owner($key));

        $this->travel(120)->seconds();
        $this->work();

        $this->assertNull($this->owner($key));
        $this->assertNotNull($this->recordFor('unique_lock.released_after_failure'));
    }

    public function test_unique_id_of_an_encrypted_job_is_hidden_in_the_lock_index()
    {
        $this->requireUniqueLockOwners();

        EncryptedUniqueJob::dispatch('jane@example.com');

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/locks/unique')
            ->assertOk()
            ->assertJsonPath('locks.0.unique_id', '[encrypted]')
            ->assertJsonPath('locks.0.key', app(UniqueLockDetails::class)->key(new EncryptedUniqueJob('jane@example.com')))
            ->assertJsonPath('locks.0.owner', $this->owner(app(UniqueLockDetails::class)->key(new EncryptedUniqueJob('jane@example.com'))));
    }

    protected function owner($key)
    {
        $lock = Cache::lock($key);

        return (fn () => $this->getCurrentOwner())->call($lock);
    }
}
