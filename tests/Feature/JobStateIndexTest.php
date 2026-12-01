<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\IntegrationTest;

class JobStateIndexTest extends IntegrationTest
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_jobs_pushed_without_delay_are_not_indexed_as_delayed_or_reserved()
    {
        Queue::push(new Jobs\BasicJob);

        $this->assertSame(0, $this->repository()->countDelayed());
        $this->assertSame(0, $this->repository()->countReserved());
    }

    public function test_jobs_pushed_with_a_delay_are_indexed_as_scheduled()
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now());

        $id = Queue::later(60, new Jobs\BasicJob);

        $this->assertEquals(CarbonImmutable::now()->getTimestamp() + 60, $this->score('delayed_jobs', $id));
        $this->assertSame(1, $this->repository()->countDelayed());

        $job = $this->repository()->getDelayed('scheduled')->first();
        $this->assertSame($id, $job->id);
        $this->assertSame('scheduled', $job->delay_type);
        $this->assertEquals(CarbonImmutable::now()->getTimestamp() + 60, $job->available_at);
        $this->assertCount(0, $this->repository()->getDelayed('retry'));
        $this->assertCount(1, $this->repository()->getDelayed());
    }

    public function test_scheduled_jobs_outlive_the_pending_trim_window()
    {
        $id = Queue::later(now()->addHours(3), new Jobs\BasicJob);

        $this->assertGreaterThan(3 * 60 * 60, Redis::connection('horizon')->ttl($id));
    }

    public function test_retried_payloads_that_carry_an_old_delay_are_not_indexed_as_delayed()
    {
        Queue::connection('redis')->pushRaw(json_encode([
            'id' => 'retried-job', 'uuid' => 'retried-job', 'displayName' => 'foo', 'attempts' => 0, 'delay' => 60,
            'job' => 'foo', 'data' => [],
        ]), 'default');

        $this->assertSame(0, $this->repository()->countDelayed());
    }

    public function test_migrated_jobs_are_removed_from_the_delayed_index()
    {
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo', 'attempts' => 0]));

        $this->repository()->pushed('redis', 'default', $payload);
        $this->repository()->delayed('redis', 'default', $payload, 60);
        $this->repository()->migrated('redis', 'default', collect([$payload]));

        $this->assertNull($this->score('delayed_jobs', 1));
    }

    public function test_delayed_jobs_move_to_reserved_once_they_are_popped()
    {
        $id = Queue::later(60, new Jobs\BasicJob);

        $this->travel(2)->minutes();

        $job = Queue::connection('redis')->pop('default');

        $this->assertSame($id, $job->getJobId());
        $this->assertNull($this->score('delayed_jobs', $id));
        $this->assertNotNull($this->score('reserved_jobs', $id));
    }

    public function test_reserved_jobs_are_indexed_by_their_reservation_time()
    {
        $id = Queue::push(new Jobs\BasicJob);

        Queue::connection('redis')->pop('default');

        $this->assertSame(1, $this->repository()->countReserved());
        $this->assertEqualsWithDelta(microtime(true), $this->score('reserved_jobs', $id), 5);

        $job = $this->repository()->getReserved()->first();
        $this->assertSame($id, $job->id);
        $this->assertSame('reserved', $job->status);
        $this->assertSame(0, $job->index);
    }

    public function test_reserved_jobs_keep_their_details_when_the_pending_record_expired()
    {
        $id = Queue::push(new Jobs\BasicJob);

        Redis::connection('horizon')->del($id);

        Queue::connection('redis')->pop('default');

        $job = $this->repository()->getReserved()->first();
        $this->assertSame($id, $job->id);
        $this->assertSame(Jobs\BasicJob::class, $job->name);
        $this->assertSame('default', $job->queue);
    }

    public function test_jobs_released_with_a_delay_move_from_reserved_to_delayed_as_retries()
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now());

        $id = Queue::push(new Jobs\BasicJob);

        Queue::connection('redis')->pop('default')->release(30);

        $this->assertNull($this->score('reserved_jobs', $id));
        $this->assertEquals(CarbonImmutable::now()->getTimestamp() + 30, $this->score('delayed_jobs', $id));
        $this->assertSame($id, $this->repository()->getDelayed('retry')->first()->id);
        $this->assertCount(0, $this->repository()->getDelayed('scheduled'));
    }

    public function test_jobs_released_without_a_delay_are_only_removed_from_reserved()
    {
        $id = Queue::push(new Jobs\BasicJob);

        Queue::connection('redis')->pop('default')->release(0);

        $this->assertNull($this->score('reserved_jobs', $id));
        $this->assertNull($this->score('delayed_jobs', $id));
    }

    public function test_completed_jobs_are_removed_from_the_indexes()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $this->work();

        $this->assertNull($this->score('reserved_jobs', $id));
        $this->assertNull($this->score('delayed_jobs', $id));
    }

    public function test_failed_jobs_are_removed_from_the_indexes()
    {
        $id = Queue::push(new Jobs\FailingJob);

        $this->work();

        $this->assertSame(1, $this->failedJobs());
        $this->assertNull($this->score('reserved_jobs', $id));
        $this->assertNull($this->score('delayed_jobs', $id));
    }

    public function test_failing_a_delayed_job_removes_it_from_the_delayed_index()
    {
        $payload = new JobPayload(json_encode(['id' => 1, 'displayName' => 'foo', 'attempts' => 1]));

        $this->repository()->pushed('redis', 'default', $payload);
        $this->repository()->reserved('redis', 'default', $payload);
        $this->repository()->released('redis', 'default', $payload, 60);
        $this->repository()->failed(new Exception('Failed'), 'redis', 'default', $payload);

        $this->assertSame(0, $this->repository()->countDelayed());
        $this->assertSame(0, $this->repository()->countReserved());
    }

    public function test_purging_a_queue_removes_its_jobs_from_the_indexes()
    {
        $first = new JobPayload(json_encode(['id' => 1, 'displayName' => 'first', 'attempts' => 0]));
        $second = new JobPayload(json_encode(['id' => 2, 'displayName' => 'second', 'attempts' => 1]));

        $this->repository()->pushed('redis', 'emails', $first);
        $this->repository()->reserved('redis', 'emails', $first);
        $this->repository()->pushed('redis', 'emails', $second);
        $this->repository()->reserved('redis', 'emails', $second);
        $this->repository()->released('redis', 'emails', $second, 60);

        $this->repository()->purge('emails');

        $this->assertSame(0, $this->repository()->countReserved());
        $this->assertSame(0, $this->repository()->countDelayed());
    }

    public function test_old_entries_are_trimmed_from_the_indexes()
    {
        config(['horizon.trim.reserved' => 60, 'horizon.trim.delayed' => 60]);
        $this->app->forgetInstance(JobRepository::class);

        $stale = new JobPayload(json_encode(['id' => 1, 'displayName' => 'stale', 'attempts' => 1]));
        $fresh = new JobPayload(json_encode(['id' => 2, 'displayName' => 'fresh', 'attempts' => 1]));
        $stuck = new JobPayload(json_encode(['id' => 3, 'displayName' => 'stuck', 'attempts' => 0]));

        $this->repository()->pushed('redis', 'default', $stale);
        $this->repository()->reserved('redis', 'default', $stale);
        $this->repository()->released('redis', 'default', $stale, 10);
        $this->repository()->pushed('redis', 'default', $fresh);
        $this->repository()->reserved('redis', 'default', $fresh);
        $this->repository()->released('redis', 'default', $fresh, 3 * 60 * 60);
        $this->repository()->pushed('redis', 'default', $stuck);
        $this->repository()->reserved('redis', 'default', $stuck);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(90));

        $this->repository()->trimRecentJobs();

        $this->assertNull($this->score('delayed_jobs', 1));
        $this->assertNotNull($this->score('delayed_jobs', 2));
        $this->assertNull($this->score('reserved_jobs', 3));
    }

    public function test_pending_jobs_for_a_queue_are_listed_in_queue_order()
    {
        $first = Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob, '', 'other');
        $second = Queue::push(new Jobs\BasicJob);
        $third = Queue::push(new Jobs\BasicJob);

        $jobs = $this->repository()->getPendingForQueue('redis', 'default');

        $this->assertSame([$first, $second, $third], $jobs->pluck('id')->all());
        $this->assertSame([0, 1, 2], $jobs->pluck('index')->all());
        $this->assertSame('pending', $jobs->first()->status);
        $this->assertSame(Jobs\BasicJob::class, $jobs->first()->name);

        $page = $this->repository()->getPendingForQueue('redis', 'default', 0);

        $this->assertSame([$second, $third], $page->pluck('id')->all());
        $this->assertSame([1, 2], $page->pluck('index')->all());
    }

    /**
     * Get the job repository.
     *
     * @return \Laravel\Horizon\Repositories\RedisJobRepository
     */
    protected function repository()
    {
        return $this->app->make(JobRepository::class);
    }

    /**
     * Get the score of the given job in the given index.
     *
     * @param  string  $key
     * @param  string  $id
     * @return float|null
     */
    protected function score($key, $id)
    {
        $score = Redis::connection('horizon')->zscore($key, $id);

        return $score === null || $score === false ? null : (float) $score;
    }
}
