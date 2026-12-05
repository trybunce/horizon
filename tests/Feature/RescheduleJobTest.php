<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\JobRescheduler;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\IntegrationTest;

class RescheduleJobTest extends IntegrationTest
{
    use CapturesJobLogs;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_delayed_job_can_be_rescheduled_on_its_queue()
    {
        Queue::later(60, new Jobs\BasicJob);
        Queue::later(120, new Jobs\BasicJob);

        [$payload] = array_keys($this->delayed());

        $this->assertTrue(Queue::connection('redis')->reschedule('default', $payload, 2000000000));
        $this->assertEquals(2000000000, $this->delayed()[$payload]);
        $this->assertSame($payload, array_key_last($this->delayed()));
    }

    public function test_a_job_that_is_no_longer_delayed_is_not_rescheduled_on_its_queue()
    {
        Queue::push(new Jobs\BasicJob);

        $payload = Redis::connection()->lindex('queues:default', 0);

        $this->assertFalse(Queue::connection('redis')->reschedule('default', $payload, 2000000000));
        $this->assertSame([], $this->delayed());
        $this->assertSame([$payload], Redis::connection()->lrange('queues:default', 0, -1));
    }

    public function test_a_delayed_job_can_be_rescheduled()
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now());

        $id = Queue::later(60, new Jobs\BasicJob);

        $availableAt = CarbonImmutable::now()->addDays(30)->getTimestamp();

        $this->assertSame(JobRescheduler::RESCHEDULED, app(JobRescheduler::class)->reschedule($id, $availableAt));

        $job = app(JobRepository::class)->getJobs([$id])->first();

        $this->assertEquals([$availableAt], array_values($this->delayed()));
        $this->assertEquals($availableAt, $job->available_at);
        $this->assertEquals(30 * 86400, $job->delay);
        $this->assertSame('pending', $job->status);
        $this->assertEquals($availableAt, Redis::connection('horizon')->zscore('delayed_jobs', $id));
        $this->assertGreaterThan(30 * 86400, Redis::connection('horizon')->ttl($id));
    }

    public function test_a_job_rescheduled_to_a_past_time_runs_now()
    {
        $id = Queue::later(600, new Jobs\BasicJob);

        $this->assertSame(JobRescheduler::PERFORMED, app(JobRescheduler::class)->reschedule($id, time() - 60));

        $job = app(JobRepository::class)->getJobs([$id])->first();

        $this->assertSame([], $this->delayed());
        $this->assertSame(1, Redis::connection()->llen('queues:default:notify'));
        $this->assertSame($id, Queue::connection('redis')->pop('default')->getJobId());
        $this->assertSame('0', $job->delay);
        $this->assertSame(0, app(JobRepository::class)->countDelayed());
    }

    public function test_a_job_that_left_the_delayed_queue_does_not_run_now()
    {
        $id = Queue::later(600, new Jobs\BasicJob);

        Redis::connection()->del('queues:default:delayed');

        $this->assertSame(JobRescheduler::NO_LONGER_DELAYED, app(JobRescheduler::class)->reschedule($id, time() - 60));
        $this->assertSame(0, Redis::connection()->llen('queues:default'));
    }

    public function test_rescheduled_jobs_are_logged_with_who_rescheduled_them()
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now()->addYear()->setTime(12, 0));

        $id = Queue::later(60, new Jobs\BasicJob);
        $other = Queue::later(60, new Jobs\BasicJob);

        app(JobRescheduler::class)->reschedule($id, CarbonImmutable::now()->addHour()->getTimestamp(), ['origin' => 'dashboard', 'user' => 7]);
        app(JobRescheduler::class)->reschedule($other, CarbonImmutable::now()->subHour()->getTimestamp(), ['origin' => 'command']);

        $records = collect($this->records())->where('event', 'job.rescheduled')->values();

        $this->assertCount(2, $records);
        $this->assertSame('info', $records[0]['level']);
        $this->assertSame("[job:{$id}] was rescheduled to run at {$now->addHour()->toIso8601String()}", $records[0]['message']);
        $this->assertSame([
            'event' => 'job.rescheduled',
            'job_id' => $id,
            'job' => Jobs\BasicJob::class,
            'connection' => 'redis',
            'queue' => 'default',
            'previous_available_at' => CarbonImmutable::now()->addMinute()->getTimestamp(),
            'available_at' => CarbonImmutable::now()->addHour()->getTimestamp(),
            'origin' => 'dashboard',
            'user' => 7,
        ], $records[0]['context']);
        $this->assertSame("[job:{$other}] was rescheduled to run now", $records[1]['message']);
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), $records[1]['context']['available_at']);
        $this->assertNull($records[1]['context']['user']);
    }

    public function test_jobs_that_were_not_rescheduled_are_not_logged()
    {
        app(JobRescheduler::class)->reschedule('missing', time() + 60);

        $this->assertSame([], collect($this->records())->where('event', 'job.rescheduled')->all());
    }

    public function test_unknown_jobs_can_not_be_rescheduled()
    {
        $this->assertSame(JobRescheduler::MISSING, app(JobRescheduler::class)->reschedule('missing', time() + 60));
    }

    public function test_only_delayed_jobs_on_redis_connections_can_be_rescheduled()
    {
        $id = Queue::push(new Jobs\BasicJob);

        app(JobRepository::class)->pushed('sync', 'default', new JobPayload(json_encode([
            'id' => 'sync-job', 'displayName' => 'foo', 'attempts' => 0,
        ])));

        app(JobRepository::class)->delayed('sync', 'default', new JobPayload(json_encode([
            'id' => 'sync-job', 'displayName' => 'foo', 'attempts' => 0,
        ])), 60);

        $this->assertSame(JobRescheduler::NOT_DELAYED, app(JobRescheduler::class)->reschedule($id, time() + 60));
        $this->assertSame(JobRescheduler::NOT_DELAYED, app(JobRescheduler::class)->reschedule('sync-job', time() + 60));
    }

    public function test_jobs_that_left_the_delayed_queue_are_not_rescheduled()
    {
        $id = Queue::later(60, new Jobs\BasicJob);

        Redis::connection()->del('queues:default:delayed');

        $this->assertSame(JobRescheduler::NO_LONGER_DELAYED, app(JobRescheduler::class)->reschedule($id, time() + 600));
        $this->assertSame(0, Redis::connection()->exists('queues:default:delayed'));
    }

    /**
     * Configure the environment.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);
    }

    /**
     * Get the raw payloads delayed on the default queue, with the time they become available.
     *
     * @return array
     */
    protected function delayed()
    {
        return Redis::connection()->zrange('queues:default:delayed', 0, -1, ['withscores' => true]);
    }
}
