<?php

namespace Laravel\Horizon\Tests\Feature;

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
}
