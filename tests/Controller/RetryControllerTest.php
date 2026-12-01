<?php

namespace Laravel\Horizon\Tests\Controller;

use Exception;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;

class RetryControllerTest extends ControllerTest
{
    public function test_failed_jobs_can_be_retried_in_bulk()
    {
        $this->storeFailedJob('first');
        $this->storeFailedJob('second');
        $pending = Queue::push(new BasicJob);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/jobs/retry', ['ids' => ['first', 'second', 'first', $pending, 'missing']])
            ->assertOk()
            ->assertExactJson(['retried' => 2]);

        $retries = array_map(fn ($payload) => json_decode($payload, true), Redis::connection()->lrange('queues:default', 0, -1));

        $this->assertSame([null, 'first', 'second'], array_map(fn ($payload) => $payload['retry_of'] ?? null, $retries));
        $this->assertNotNull(Redis::connection('horizon')->hget('first', 'retried_by'));
    }

    public function test_bulk_retries_are_limited_to_500_jobs()
    {
        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/jobs/retry', ['ids' => array_map('strval', range(1, 501))])
            ->assertStatus(422);
    }

    /**
     * Store a failed job.
     *
     * @param  string  $id
     * @return void
     */
    protected function storeFailedJob($id)
    {
        resolve(JobRepository::class)->failed(new Exception('Failed'), 'redis', 'default', new JobPayload(json_encode([
            'id' => $id, 'uuid' => $id, 'displayName' => 'foo', 'attempts' => 1, 'job' => 'foo', 'data' => [],
        ])));
    }
}
