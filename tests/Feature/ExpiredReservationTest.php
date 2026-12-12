<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events\JobsMigrated;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\IntegrationTest;

class ExpiredReservationTest extends IntegrationTest
{
    public function test_an_expired_reservation_put_back_on_the_queue_is_no_longer_in_progress()
    {
        $id = Queue::push(new Jobs\BasicJob);

        Queue::connection('redis')->pop('default');

        $this->travel(5)->minutes();

        $migrated = null;
        Event::listen(JobsMigrated::class, function ($event) use (&$migrated) {
            $migrated = $event;
        });

        Queue::connection('redis')->migrateExpiredJobs('queues:default:reserved', 'queues:default');

        $this->assertSame('queues:default:reserved', $migrated->from);
        $this->assertIsFloat($migrated->migratedAt);
        $this->assertNull($this->score('reserved_jobs', $id));
        $this->assertSame(0, $this->repository()->countReserved());
        $this->assertSame(['pending', null, null], array_values(
            Redis::connection('horizon')->hmget($id, ['status', 'pid', 'host'])
        ));
    }

    public function test_a_job_reserved_again_by_another_worker_after_it_was_put_back_stays_in_progress()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $expired = Queue::connection('redis')->pop('default')->getReservedJob();

        $migratedAt = microtime(true);

        // Another worker reserves the job again before the migration is recorded...
        $reservedAgain = json_encode(['attempts' => 2] + json_decode($expired, true));

        usleep(2000);

        $this->repository()->reserved('redis', 'default', new JobPayload($reservedAgain));

        $this->recordMigration($expired, $migratedAt);

        $this->assertNotNull($this->score('reserved_jobs', $id));
        $this->assertSame('reserved', Redis::connection('horizon')->hget($id, 'status'));
        $this->assertSame($reservedAgain, Redis::connection('horizon')->hget($id, 'payload'));
        $this->assertSame((string) getmypid(), Redis::connection('horizon')->hget($id, 'pid'));
    }

    public function test_a_reservation_newer_than_the_migration_is_kept()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $payload = Queue::connection('redis')->pop('default')->getReservedJob();

        $this->recordMigration($payload, microtime(true) - 60);

        $this->assertNotNull($this->score('reserved_jobs', $id));
        $this->assertSame('reserved', Redis::connection('horizon')->hget($id, 'status'));
    }

    public function test_jobs_that_are_no_longer_reserved_are_left_alone()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $payload = Queue::connection('redis')->pop('default')->getReservedJob();

        $this->repository()->completed(new JobPayload($payload));

        $this->recordMigration($payload, microtime(true));

        $this->assertSame('completed', Redis::connection('horizon')->hget($id, 'status'));
    }

    public function test_jobs_put_back_from_the_delayed_set_do_not_leave_the_in_progress_list()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $payload = Queue::connection('redis')->pop('default')->getReservedJob();

        event((new JobsMigrated([$payload]))->connection('redis')->queue('default')->from('queues:default:delayed'));

        $this->assertNotNull($this->score('reserved_jobs', $id));
    }

    /**
     * Record that the given reserved payload was put back on the default queue.
     *
     * @param  string  $payload
     * @param  float  $migratedAt
     * @return void
     */
    protected function recordMigration($payload, $migratedAt)
    {
        event((new JobsMigrated([$payload]))
            ->connection('redis')
            ->queue('default')
            ->from('queues:default:reserved')
            ->at($migratedAt));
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
