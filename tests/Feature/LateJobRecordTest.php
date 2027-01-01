<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events\JobReleased;
use Laravel\Horizon\Events\JobsMigrated;
use Laravel\Horizon\LostJobReleaser;
use Laravel\Horizon\Tests\IntegrationTest;

class LateJobRecordTest extends IntegrationTest
{
    public function test_a_job_another_worker_reserved_before_its_move_is_recorded_stays_in_progress()
    {
        $id = Queue::later(60, new Jobs\BasicJob);

        $moved = $this->moveDelayedJobs();

        $reserved = Queue::connection('redis')->pop('default')->getReservedJob();
        $record = $this->record($id);

        event($moved);

        $this->assertSame($record, $this->record($id));
        $this->assertSame('reserved', $record['status']);
        $this->assertSame($reserved, $record['payload']);
        $this->assertSame('0', $record['delay']);
    }

    public function test_the_job_of_a_dead_worker_is_put_back_when_its_move_was_recorded_late()
    {
        $id = Queue::later(60, new Jobs\BasicJob);

        $moved = $this->moveDelayedJobs();

        Queue::connection('redis')->pop('default');

        event($moved);

        Redis::connection('horizon')->hset($id, 'pid', $this->deadProcessId());

        $this->assertSame(1, resolve(LostJobReleaser::class)->release());
        $this->assertSame($id, Queue::connection('redis')->pop('default')->getJobId());
    }

    public function test_a_job_that_finished_before_its_move_is_recorded_stays_completed()
    {
        $id = Queue::later(60, new Jobs\BasicJob);

        $moved = $this->moveDelayedJobs();

        Queue::connection('redis')->pop('default')->delete();

        event($moved);

        $this->assertSame('completed', $this->record($id)['status']);
    }

    public function test_a_job_released_again_before_its_move_is_recorded_stays_delayed()
    {
        $id = Queue::later(60, new Jobs\BasicJob);

        $moved = $this->moveDelayedJobs();

        Queue::connection('redis')->pop('default')->release(90);

        $record = $this->record($id);

        event($moved);

        $this->assertSame($record, $this->record($id));
        $this->assertSame('90', $record['delay']);
        $this->assertSame(1, $this->repository()->countDelayed());
    }

    public function test_a_job_released_by_an_earlier_run_is_pending_once_it_is_moved()
    {
        $id = Queue::push(new Jobs\BasicJob);

        Queue::connection('redis')->pop('default')->release(60);

        event($this->moveDelayedJobs());

        $record = $this->record($id);

        $this->assertSame('pending', $record['status']);
        $this->assertSame('0', $record['delay']);
        $this->assertSame(0, $this->repository()->countDelayed());
    }

    public function test_only_the_jobs_nobody_reserved_are_pending_when_many_are_moved_at_once()
    {
        $ids = collect(range(1, 101))->map(fn () => Queue::later(60, new Jobs\BasicJob));

        $moved = $this->moveDelayedJobs();

        $reserved = Queue::connection('redis')->pop('default')->getJobId();

        event($moved);

        $jobs = $this->repository()->getJobs($ids->all());

        $this->assertSame([$reserved], $jobs->where('status', 'reserved')->pluck('id')->all());
        $this->assertCount(100, $jobs->where('status', 'pending'));
        $this->assertSame(['0'], $jobs->pluck('delay')->unique()->all());
        $this->assertSame(0, $this->repository()->countDelayed());
    }

    public function test_a_job_another_worker_reserved_before_its_release_is_recorded_stays_in_progress()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $released = $this->releaseJob();

        Queue::connection('redis')->pop('default');

        $record = $this->record($id);

        event($released);

        $this->assertSame($record, $this->record($id));
        $this->assertSame('reserved', $record['status']);
        $this->assertSame(1, $this->repository()->countReserved());
    }

    public function test_the_job_of_a_dead_worker_is_put_back_when_its_earlier_release_was_recorded_late()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $released = $this->releaseJob();

        Queue::connection('redis')->pop('default');

        event($released);

        Redis::connection('horizon')->hset($id, 'pid', $this->deadProcessId());

        $this->assertSame(1, resolve(LostJobReleaser::class)->release());
        $this->assertSame($id, Queue::connection('redis')->pop('default')->getJobId());
    }

    public function test_a_released_job_nobody_reserved_is_pending_when_its_release_is_recorded()
    {
        $id = Queue::push(new Jobs\BasicJob);

        event($this->releaseJob());

        $record = $this->record($id);

        $this->assertSame('pending', $record['status']);
        $this->assertSame('0', $record['delay']);
        $this->assertSame(0, $this->repository()->countReserved());
    }

    /**
     * Reserve the next job and release it without a delay, and get the event that records the release without firing it.
     *
     * @return \Laravel\Horizon\Events\JobReleased
     */
    protected function releaseJob()
    {
        $job = Queue::connection('redis')->pop('default');

        return Event::fakeFor(function () use ($job) {
            $job->release();

            return Event::dispatched(JobReleased::class)->first()[0];
        }, [JobReleased::class]);
    }

    /**
     * Move the delayed jobs onto their queue once they are due, and get the event that records the move without firing it.
     *
     * @return \Laravel\Horizon\Events\JobsMigrated
     */
    protected function moveDelayedJobs()
    {
        $this->travel(61)->seconds();

        return Event::fakeFor(function () {
            $queue = Queue::connection('redis');
            $key = $queue->redisKey('default');

            $queue->migrateExpiredJobs($key.':delayed', $key);

            return Event::dispatched(JobsMigrated::class)->first()[0];
        }, [JobsMigrated::class]);
    }

    /**
     * Get everything that Horizon recorded about the given job.
     *
     * @param  string  $id
     * @return array<string, string>
     */
    protected function record($id)
    {
        return Redis::connection('horizon')->hgetall($id);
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
}
