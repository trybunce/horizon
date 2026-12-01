<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\UniqueJob;

class QueuedJobsControllerTest extends ControllerTest
{
    public function test_a_pending_job_can_be_deleted()
    {
        $id = Queue::push(new BasicJob);
        $other = Queue::push(new BasicJob);

        $this->actingAs(new Fakes\User)->delete('/horizon/api/jobs/'.$id)->assertNoContent();

        $this->assertSame([$other], array_map(
            fn ($payload) => json_decode($payload)->id, Redis::connection()->lrange('queues:default', 0, -1)
        ));
        $this->assertSame(1, Redis::connection()->llen('queues:default:notify'));
        $this->assertCount(0, resolve(JobRepository::class)->getJobs([$id]));
        $this->assertNull(Redis::connection('horizon')->zscore('pending_jobs', $id));
        $this->assertNull(Redis::connection('horizon')->zscore('recent_jobs', $id));
    }

    public function test_a_delayed_job_can_be_deleted()
    {
        $id = Queue::later(60, new BasicJob);

        $this->actingAs(new Fakes\User)->delete('/horizon/api/jobs/'.$id)->assertNoContent();

        $this->assertSame(0, Redis::connection()->zcard('queues:default:delayed'));
        $this->assertSame(0, resolve(JobRepository::class)->countDelayed());
        $this->assertCount(0, resolve(JobRepository::class)->getJobs([$id]));
    }

    public function test_deleting_a_job_releases_its_unique_lock()
    {
        UniqueJob::dispatch('pending');

        $id = json_decode(Redis::connection()->lindex('queues:default', 0))->id;

        $this->actingAs(new Fakes\User)->delete('/horizon/api/jobs/'.$id)->assertNoContent();

        $this->assertTrue(Cache::lock(UniqueLock::getKey(new UniqueJob('pending')), 10)->get());
    }

    public function test_unknown_jobs_can_not_be_deleted()
    {
        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/jobs/missing')->assertNotFound();
    }

    public function test_only_pending_and_delayed_jobs_can_be_deleted()
    {
        $id = Queue::push(new BasicJob);

        Queue::connection('redis')->pop('default');

        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/jobs/'.$id)->assertStatus(422);

        $this->assertSame(1, Redis::connection()->zcard('queues:default:reserved'));
    }

    public function test_jobs_on_connections_that_do_not_use_redis_can_not_be_deleted()
    {
        resolve(JobRepository::class)->pushed('sync', 'default', new JobPayload(json_encode([
            'id' => 'sync-job', 'displayName' => 'foo', 'attempts' => 0,
        ])));

        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/jobs/sync-job')->assertStatus(422);
    }

    public function test_deleting_a_job_a_worker_already_took_is_a_conflict()
    {
        $id = Queue::push(new BasicJob);

        Redis::connection()->del('queues:default');

        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/jobs/'.$id)->assertStatus(409);

        $this->assertCount(1, resolve(JobRepository::class)->getJobs([$id]));
    }

    public function test_jobs_can_be_deleted_in_bulk()
    {
        $first = Queue::push(new BasicJob);
        $second = Queue::later(60, new BasicJob);

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/jobs', ['ids' => [$first, $second, $first, 'missing']])
            ->assertOk()
            ->assertExactJson(['deleted' => 2, 'skipped' => 1]);

        $this->assertSame(0, Redis::connection()->llen('queues:default'));
        $this->assertSame(0, Redis::connection()->zcard('queues:default:delayed'));
    }

    public function test_bulk_ids_must_be_a_list_of_at_most_500_strings()
    {
        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/jobs')->assertStatus(422);

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/jobs', ['ids' => [['nested']]])
            ->assertStatus(422);

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/jobs', ['ids' => array_map('strval', range(1, 501))])
            ->assertStatus(422);
    }
}
