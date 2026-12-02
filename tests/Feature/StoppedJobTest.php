<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Tests\IntegrationTest;

class StoppedJobTest extends IntegrationTest
{
    public function test_a_stopped_job_is_failed_instead_of_running_again()
    {
        $id = Queue::push(new Jobs\BasicJob);

        Queue::connection('redis')->pop('default');

        resolve(JobRepository::class)->markAsStopped($id);

        $this->travel(5)->minutes();

        $this->work();

        $job = resolve(JobRepository::class)->getJobs([$id])->first();

        $this->assertSame('failed', $job->status);
        $this->assertStringContainsString('The job was stopped from the dashboard.', $job->exception);
        $this->assertSame(0, Redis::connection()->llen('queues:default'));
        $this->assertSame(0, Redis::connection()->zcard('queues:default:reserved'));
    }

    public function test_a_job_that_was_not_stopped_runs_again()
    {
        $id = Queue::push(new Jobs\BasicJob);

        Queue::connection('redis')->pop('default');

        $this->travel(5)->minutes();

        $this->worker()->runNextJob('redis', 'default', tap($this->workerOptions(), function ($options) {
            $options->maxTries = 3;
        }));

        $this->assertSame('completed', resolve(JobRepository::class)->getJobs([$id])->first()->status);
    }

    public function test_the_stopped_flag_expires()
    {
        config(['horizon.cancel_expires' => 2]);

        resolve(JobRepository::class)->markAsStopped('stopped-job');

        $ttl = Redis::connection('horizon')->ttl('stopped_job:stopped-job');

        $this->assertGreaterThan(60, $ttl);
        $this->assertLessThanOrEqual(120, $ttl);
    }
}
