<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;

class PerformJobsControllerTest extends ControllerTest
{
    public function test_a_delayed_job_can_be_performed_now()
    {
        $id = Queue::later(60, new BasicJob);

        $this->actingAs(new Fakes\User)->post('/horizon/api/jobs/perform/'.$id)->assertNoContent();

        $this->assertSame(0, Redis::connection()->zcard('queues:default:delayed'));
        $this->assertSame(1, Redis::connection()->llen('queues:default:notify'));
        $this->assertSame($id, Queue::connection('redis')->pop('default')->getJobId());

        $this->assertSame(0, resolve(JobRepository::class)->countDelayed());
    }

    public function test_performing_a_delayed_job_marks_it_as_pending()
    {
        $id = Queue::later(60, new BasicJob);

        $this->actingAs(new Fakes\User)->post('/horizon/api/jobs/perform/'.$id)->assertNoContent();

        $job = resolve(JobRepository::class)->getJobs([$id])->first();

        $this->assertSame('pending', $job->status);
        $this->assertSame('0', $job->delay);
    }

    public function test_unknown_jobs_can_not_be_performed()
    {
        $this->actingAs(new Fakes\User)->postJson('/horizon/api/jobs/perform/missing')->assertNotFound();
    }

    public function test_jobs_that_are_no_longer_delayed_can_not_be_performed()
    {
        $id = Queue::push(new BasicJob);

        $this->actingAs(new Fakes\User)->postJson('/horizon/api/jobs/perform/'.$id)->assertStatus(409);

        $this->assertSame(1, Redis::connection()->llen('queues:default'));
    }

    public function test_jobs_on_connections_that_do_not_use_redis_can_not_be_performed()
    {
        resolve(JobRepository::class)->pushed('sync', 'default', new JobPayload(json_encode([
            'id' => 'sync-job', 'displayName' => 'foo', 'attempts' => 0,
        ])));

        $this->actingAs(new Fakes\User)->postJson('/horizon/api/jobs/perform/sync-job')->assertStatus(422);
    }

    public function test_delayed_jobs_can_be_performed_in_bulk()
    {
        $delayed = Queue::later(60, new BasicJob);
        $pending = Queue::push(new BasicJob);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/jobs/perform', ['ids' => [$delayed, $pending, 'missing']])
            ->assertOk()
            ->assertExactJson(['performed' => 1, 'skipped' => 2]);

        $this->assertSame(0, Redis::connection()->zcard('queues:default:delayed'));
        $this->assertSame(2, Redis::connection()->llen('queues:default'));
    }
}
