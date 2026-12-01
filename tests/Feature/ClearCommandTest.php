<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;

class ClearCommandTest extends IntegrationTest
{
    public function test_queue_is_cleared_when_the_job_repository_cannot_purge()
    {
        $this->app->instance(JobRepository::class, Mockery::mock(JobRepository::class));

        Redis::connection()->rpush('queues:default', json_encode(['id' => 1]));

        $this->artisan('horizon:clear', ['connection' => 'redis', '--queue' => 'default', '--force' => true])
            ->expectsOutputToContain('Cleared 1 jobs from the [default] queue.')
            ->assertExitCode(0);

        $this->assertSame(0, Redis::connection()->llen('queues:default'));
    }

    public function test_clearing_a_queue_releases_the_unique_locks_of_pending_and_delayed_jobs()
    {
        Jobs\UniqueJob::dispatch('pending');
        Jobs\UniqueJob::dispatch('delayed')->delay(60);

        $this->assertTrue($this->lockIsHeld('pending'));
        $this->assertTrue($this->lockIsHeld('delayed'));

        $this->artisan('horizon:clear', ['connection' => 'redis', '--queue' => 'default', '--force' => true])
            ->expectsOutputToContain('Cleared 2 jobs from the [default] queue.')
            ->assertExitCode(0);

        $this->assertFalse($this->lockIsHeld('pending'));
        $this->assertFalse($this->lockIsHeld('delayed'));
    }

    public function test_clearing_a_queue_keeps_the_unique_locks_of_running_jobs()
    {
        Jobs\UniqueJob::dispatch('running');

        Queue::connection('redis')->pop('default');

        $this->artisan('horizon:clear', ['connection' => 'redis', '--queue' => 'default', '--force' => true])
            ->assertExitCode(0);

        $this->assertTrue($this->lockIsHeld('running'));
    }

    public function test_clearing_a_queue_releases_the_unique_locks_of_encrypted_jobs()
    {
        $this->app['config']->set('app.key', 'base64:UTyp33UhGolgzCK5CJmT+hNHcA+dJyp3+oINtX+VoPI=');

        Jobs\EncryptedUniqueJob::dispatch('encrypted');

        $this->assertStringNotContainsString('O:', json_decode(Redis::connection()->lindex('queues:default', 0), true)['data']['command']);

        $this->artisan('horizon:clear', ['connection' => 'redis', '--queue' => 'default', '--force' => true])
            ->assertExitCode(0);

        $this->assertFalse($this->lockIsHeld('encrypted', Jobs\EncryptedUniqueJob::class));
    }

    public function test_an_unserializable_payload_does_not_stop_the_clear()
    {
        Jobs\UniqueJobWithMissingModel::dispatch();
        Jobs\UniqueJob::dispatch('pending');

        $this->artisan('horizon:clear', ['connection' => 'redis', '--queue' => 'default', '--force' => true])
            ->expectsOutputToContain('Cleared 2 jobs from the [default] queue.')
            ->assertExitCode(0);

        $this->assertFalse($this->lockIsHeld('pending'));
        $this->assertSame(0, Redis::connection()->llen('queues:default'));
    }

    /**
     * Determine if the unique lock of the job with the given key is held.
     *
     * @param  string  $key
     * @param  string  $class
     * @return bool
     */
    protected function lockIsHeld($key, $class = Jobs\UniqueJob::class)
    {
        $lock = Cache::lock(UniqueLock::getKey(new $class($key)), 10);

        if (! $lock->get()) {
            return true;
        }

        $lock->release();

        return false;
    }
}
