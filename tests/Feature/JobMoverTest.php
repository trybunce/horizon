<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events\JobsMoved;
use Laravel\Horizon\JobMover;
use Laravel\Horizon\Locks\InsightRepository;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\Feature\Concerns\InteractsWithUniqueLocks;
use Laravel\Horizon\Tests\IntegrationTest;

class JobMoverTest extends IntegrationTest
{
    use CapturesJobLogs, InteractsWithUniqueLocks;

    public function test_ready_jobs_are_moved_before_delayed_jobs_up_to_the_limit()
    {
        $first = Queue::push(new Jobs\BasicJob);
        $second = Queue::push(new Jobs\BasicJob);
        $delayed = Queue::later(60, new Jobs\BasicJob);
        Queue::later(120, new Jobs\BasicJob);

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['source' => 'both', 'limit' => 3]);

        $this->assertSame(['moved' => 3, 'skipped' => 0, 'dry_run' => false], $result);
        $this->assertSame([$first, $second], $this->ids(Redis::connection()->lrange('queues:low', 0, -1)));
        $this->assertSame([$delayed], $this->ids(Redis::connection()->zrange('queues:low:delayed', 0, -1)));
        $this->assertSame(1, Redis::connection()->zcard('queues:default:delayed'));
    }

    public function test_only_ready_jobs_are_moved_by_default()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::later(60, new Jobs\BasicJob);

        $this->assertSame(1, $this->mover()->move('redis', 'default', 'redis', 'low')['moved']);
        $this->assertSame(1, Redis::connection()->zcard('queues:default:delayed'));
    }

    public function test_only_delayed_jobs_are_moved_from_the_delayed_source()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::later(60, new Jobs\BasicJob);

        $this->assertSame(1, $this->mover()->move('redis', 'default', 'redis', 'low', ['source' => 'delayed'])['moved']);
        $this->assertSame(1, Redis::connection()->llen('queues:default'));
        $this->assertSame(1, Redis::connection()->zcard('queues:low:delayed'));
    }

    public function test_jobs_are_moved_a_chunk_at_a_time_keeping_their_order()
    {
        config(['horizon.move.chunk' => 2]);

        $ids = collect(range(1, 5))->map(fn () => Queue::push(new Jobs\BasicJob))->all();

        $this->assertSame(5, $this->mover()->move('redis', 'default', 'redis', 'low', ['limit' => 10])['moved']);
        $this->assertSame($ids, $this->ids(Redis::connection()->lrange('queues:low', 0, -1)));
    }

    public function test_only_the_given_jobs_are_moved()
    {
        $first = Queue::push(new Jobs\BasicJob);
        $second = Queue::push(new Jobs\BasicJob);
        $third = Queue::push(new Jobs\BasicJob);
        $delayed = Queue::later(60, new Jobs\BasicJob);
        $elsewhere = Queue::push(new Jobs\BasicJob, '', 'other');

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', [
            'source' => 'both', 'ids' => [$third, $first, $delayed, $elsewhere, 'missing', $first],
        ]);

        $this->assertSame(['moved' => 3, 'skipped' => 2, 'dry_run' => false], $result);
        $this->assertSame([$third, $first], $this->ids(Redis::connection()->lrange('queues:low', 0, -1)));
        $this->assertSame([$delayed], $this->ids(Redis::connection()->zrange('queues:low:delayed', 0, -1)));
        $this->assertSame([$second], $this->ids(Redis::connection()->lrange('queues:default', 0, -1)));
        $this->assertSame(1, Redis::connection()->llen('queues:other'));
    }

    public function test_the_given_jobs_are_only_moved_from_the_given_source_up_to_the_limit()
    {
        $first = Queue::push(new Jobs\BasicJob);
        $second = Queue::push(new Jobs\BasicJob);
        $delayed = Queue::later(60, new Jobs\BasicJob);

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['ids' => [$first, $second, $delayed], 'limit' => 1]);

        $this->assertSame(['moved' => 1, 'skipped' => 2, 'dry_run' => false], $result);
        $this->assertSame([$first], $this->ids(Redis::connection()->lrange('queues:low', 0, -1)));
        $this->assertSame(1, Redis::connection()->zcard('queues:default:delayed'));
    }

    public function test_all_the_given_jobs_are_moved_when_no_limit_is_given()
    {
        config(['horizon.move.chunk' => 500]);

        $ids = collect(range(1, JobMover::DEFAULT_LIMIT + 1))->map(fn () => Queue::push(new Jobs\BasicJob))->all();

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['ids' => $ids]);

        $this->assertSame(['moved' => JobMover::DEFAULT_LIMIT + 1, 'skipped' => 0, 'dry_run' => false], $result);
    }

    public function test_given_jobs_are_only_looked_for_where_their_records_say_they_wait()
    {
        $id = Queue::later(60, new Jobs\BasicJob);

        $scripts = 0;

        Redis::connection()->setEventDispatcher(app('events'));

        Event::listen(CommandExecuted::class, function ($event) use (&$scripts) {
            $scripts += strtolower($event->command) === 'eval' ? 1 : 0;
        });

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['source' => 'both', 'ids' => [$id]]);

        Redis::connection()->unsetEventDispatcher();

        $this->assertSame(1, $result['moved']);
        $this->assertSame(1, $scripts);
    }

    public function test_given_ready_jobs_are_moved_in_small_chunks()
    {
        $ids = collect(range(1, JobMover::READY_PAYLOAD_CHUNK + 10))->map(fn () => Queue::push(new Jobs\BasicJob))->all();

        $chunks = [];

        Event::listen(JobsMoved::class, function ($event) use (&$chunks) {
            $chunks[] = $event->payloads->count();
        });

        $this->mover()->move('redis', 'default', 'redis', 'low', ['ids' => $ids]);

        $this->assertSame([JobMover::READY_PAYLOAD_CHUNK, 10], $chunks);
        $this->assertSame($ids, $this->ids(Redis::connection()->lrange('queues:low', 0, -1)));
    }

    public function test_given_jobs_that_left_the_queue_are_skipped()
    {
        $id = Queue::push(new Jobs\BasicJob);

        Redis::connection()->del('queues:default');

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['source' => 'both', 'ids' => [$id]]);

        $this->assertSame(['moved' => 0, 'skipped' => 1, 'dry_run' => false], $result);
        $this->assertSame(0, Redis::connection()->llen('queues:low'));
    }

    public function test_only_jobs_matching_the_name_are_moved()
    {
        $first = Queue::push(new Jobs\BasicJob);
        $matching = Queue::push(new Jobs\ConditionallyFailingJob);
        $second = Queue::push(new Jobs\BasicJob);
        $delayed = Queue::later(60, new Jobs\ConditionallyFailingJob);

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['source' => 'both', 'name' => 'conditionally']);

        $this->assertSame(['moved' => 2, 'skipped' => 0, 'dry_run' => false], $result);
        $this->assertSame([$matching], $this->ids(Redis::connection()->lrange('queues:low', 0, -1)));
        $this->assertSame([$delayed], $this->ids(Redis::connection()->zrange('queues:low:delayed', 0, -1)));
        $this->assertSame([$first, $second], $this->ids(Redis::connection()->lrange('queues:default', 0, -1)));
    }

    public function test_jobs_can_be_moved_by_their_arguments()
    {
        Queue::push(new Jobs\JobWithArguments('INV-1', 10, 'secret'));
        $matching = Queue::push(new Jobs\JobWithArguments('INV-2', 20, 'secret'));

        $this->mover()->move('redis', 'default', 'redis', 'low', ['name' => 'invoice: INV-2']);

        $this->assertSame([$matching], $this->ids(Redis::connection()->lrange('queues:low', 0, -1)));
    }

    public function test_the_queue_is_searched_a_chunk_at_a_time_up_to_the_limit()
    {
        config(['horizon.move.chunk' => 2]);

        $ids = [];

        foreach ([0, 1, 0, 0, 1, 1] as $matches) {
            $ids[] = Queue::push($matches ? new Jobs\ConditionallyFailingJob : new Jobs\BasicJob);
        }

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['name' => 'conditionally', 'limit' => 2]);

        $this->assertSame(2, $result['moved']);
        $this->assertSame([$ids[1], $ids[4]], $this->ids(Redis::connection()->lrange('queues:low', 0, -1)));
    }

    public function test_no_more_jobs_than_the_max_scan_are_searched()
    {
        config(['horizon.move.chunk' => 2, 'horizon.move.max_scan' => 3]);

        $ids = [];

        foreach ([0, 0, 1, 1] as $matches) {
            $ids[] = Queue::push($matches ? new Jobs\ConditionallyFailingJob : new Jobs\BasicJob);
        }

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['name' => 'conditionally']);

        $this->assertSame(['moved' => 1, 'skipped' => 0, 'dry_run' => false], $result);
        $this->assertSame([$ids[2]], $this->ids(Redis::connection()->lrange('queues:low', 0, -1)));
    }

    public function test_the_given_jobs_must_match_the_name_as_well()
    {
        $basic = Queue::push(new Jobs\BasicJob);
        $matching = Queue::push(new Jobs\ConditionallyFailingJob);

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['ids' => [$basic, $matching], 'name' => 'conditionally']);

        $this->assertSame(['moved' => 1, 'skipped' => 1, 'dry_run' => false], $result);
        $this->assertSame([$matching], $this->ids(Redis::connection()->lrange('queues:low', 0, -1)));
    }

    public function test_a_dry_run_counts_the_jobs_that_would_be_moved_without_moving_them()
    {
        Event::fake([JobsMoved::class]);

        $ready = [Queue::push(new Jobs\BasicJob), Queue::push(new Jobs\BasicJob)];
        $delayed = Queue::later(60, new Jobs\ConditionallyFailingJob);
        Queue::later(120, new Jobs\BasicJob);

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['source' => 'both', 'limit' => 3, 'dry_run' => true]);

        $this->assertSame([
            'moved' => 3,
            'skipped' => 0,
            'dry_run' => true,
            'sample' => [
                ['id' => $ready[0], 'name' => Jobs\BasicJob::class, 'source' => 'ready'],
                ['id' => $ready[1], 'name' => Jobs\BasicJob::class, 'source' => 'ready'],
                ['id' => $delayed, 'name' => Jobs\ConditionallyFailingJob::class, 'source' => 'delayed'],
            ],
        ], $result);

        $this->assertSame(2, Redis::connection()->llen('queues:default'));
        $this->assertSame(2, Redis::connection()->zcard('queues:default:delayed'));
        $this->assertSame(0, Redis::connection()->exists('queues:low'));
        Event::assertNotDispatched(JobsMoved::class);
    }

    public function test_a_dry_run_shows_no_more_than_a_few_jobs()
    {
        collect(range(1, 7))->each(fn () => Queue::push(new Jobs\BasicJob));

        $result = $this->mover()->move('redis', 'default', 'redis', 'low', ['dry_run' => true]);

        $this->assertSame(7, $result['moved']);
        $this->assertCount(JobMover::SAMPLE_SIZE, $result['sample']);
    }

    public function test_a_dry_run_counts_the_matching_and_given_jobs()
    {
        Queue::push(new Jobs\BasicJob);
        $matching = Queue::push(new Jobs\ConditionallyFailingJob);
        $delayed = Queue::later(60, new Jobs\ConditionallyFailingJob);

        $byName = $this->mover()->move('redis', 'default', 'redis', 'low', ['source' => 'both', 'name' => 'conditionally', 'dry_run' => true]);

        $this->assertSame(2, $byName['moved']);
        $this->assertSame([$matching, $delayed], array_column($byName['sample'], 'id'));

        $byId = $this->mover()->move('redis', 'default', 'redis', 'low', ['ids' => [$matching, $delayed, 'missing'], 'dry_run' => true]);

        $this->assertSame(1, $byId['moved']);
        $this->assertSame(2, $byId['skipped']);
        $this->assertSame([['id' => $matching, 'name' => Jobs\ConditionallyFailingJob::class, 'source' => 'ready']], $byId['sample']);
        $this->assertSame(0, Redis::connection()->exists('queues:low', 'queues:low:delayed'));
    }

    public function test_each_moved_chunk_is_announced()
    {
        config(['horizon.move.chunk' => 2]);

        $ready = [Queue::push(new Jobs\BasicJob), Queue::push(new Jobs\BasicJob), Queue::push(new Jobs\BasicJob)];
        $delayed = Queue::later(60, new Jobs\BasicJob);

        $events = [];

        Event::listen(JobsMoved::class, function ($event) use (&$events) {
            $events[] = [$event->connection, $event->from, $event->toConnection, $event->to, $event->delayed, $event->payloads->map->id()->all()];
        });

        $this->mover()->move('redis', 'default', 'redis', 'low', ['source' => 'both']);

        $this->assertSame([
            ['redis', 'default', 'redis', 'low', false, array_slice($ready, 0, 2)],
            ['redis', 'default', 'redis', 'low', false, [$ready[2]]],
            ['redis', 'default', 'redis', 'low', true, [$delayed]],
        ], $events);
    }

    public function test_the_records_of_moved_jobs_point_at_their_new_queue_and_connection()
    {
        config(['queue.connections.redis-long' => array_merge(config('queue.connections.redis'), ['retry_after' => 600])]);

        $ready = Queue::push(new Jobs\BasicJob);
        $delayed = Queue::later(60, new Jobs\BasicJob);

        $this->mover()->move('redis', 'default', 'redis-long', 'low', ['source' => 'both']);

        foreach (app(JobRepository::class)->getJobs([$ready, $delayed]) as $job) {
            $this->assertSame('redis-long', $job->connection);
            $this->assertSame('low', $job->queue);
            $this->assertSame('pending', $job->status);
        }
    }

    public function test_moving_a_job_whose_record_expired_does_not_bring_the_record_back()
    {
        $id = Queue::push(new Jobs\BasicJob);

        Redis::connection('horizon')->del($id);

        $this->mover()->move('redis', 'default', 'redis', 'low');

        $this->assertSame(0, Redis::connection('horizon')->exists($id));
        $this->assertSame(1, Redis::connection()->llen('queues:low'));
    }

    public function test_moved_jobs_count_as_pushed_onto_their_new_queue_for_the_alert_checks()
    {
        config(['horizon.alerts.enabled' => true]);

        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\ConditionallyFailingJob);

        $this->mover()->move('redis', 'default', 'redis', 'low');

        $this->assertSame(
            [Jobs\BasicJob::class, Jobs\ConditionallyFailingJob::class],
            app(JobRepository::class)->pushedQueues(0)['redis:low']
        );
    }

    public function test_the_lock_index_follows_moved_unique_jobs()
    {
        $this->requireUniqueLockOwners();

        InsightRepository::resumeWrites();

        config(['queue.connections.redis-long' => array_merge(config('queue.connections.redis'), ['retry_after' => 600])]);

        Jobs\UniqueJob::dispatch('a');

        $this->mover()->move('redis', 'default', 'redis-long', 'low');

        $locks = app(LockIndex::class)->inspect();

        $this->assertCount(1, $locks);
        $this->assertSame('redis-long', $locks[0]['connection']);
        $this->assertSame('low', $locks[0]['queue']);
        $this->assertSame('held', $locks[0]['state']);
    }

    public function test_moves_are_logged_with_their_counts_and_who_moved_the_jobs()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob);
        Queue::later(60, new Jobs\ConditionallyFailingJob);

        $this->mover()->move('redis', 'default', 'redis', 'low', ['source' => 'both', 'origin' => 'dashboard', 'user' => 7]);

        $records = collect($this->records())->where('event', 'queue.jobs_moved')->values();

        $this->assertCount(2, $records);
        $this->assertSame('warning', $records[0]['level']);
        $this->assertSame('Moved 2 jobs from [redis:default] to [redis:low]', $records[0]['message']);
        $this->assertSame([
            'event' => 'queue.jobs_moved',
            'connection' => 'redis',
            'queue' => 'default',
            'to_connection' => 'redis',
            'to_queue' => 'low',
            'delayed' => false,
            'count' => 2,
            'jobs' => [Jobs\BasicJob::class => 2],
            'origin' => 'dashboard',
            'user' => 7,
        ], $records[0]['context']);
        $this->assertSame('Moved 1 delayed job from [redis:default] to [redis:low]', $records[1]['message']);
        $this->assertSame([Jobs\ConditionallyFailingJob::class => 1], $records[1]['context']['jobs']);
    }

    public function test_jobs_can_not_be_moved_onto_the_queue_they_wait_on()
    {
        config(['queue.connections.redis-long' => array_merge(config('queue.connections.redis'), ['retry_after' => 600])]);

        Queue::push(new Jobs\BasicJob);

        $this->assertRefused('The jobs can not be moved onto the queue they wait on.', 'redis', 'default', 'redis', 'default');
        $this->assertRefused('The jobs can not be moved onto the queue they wait on.', 'redis', 'default', 'redis-long', 'default');
        $this->assertSame(1, Redis::connection()->llen('queues:default'));
    }

    public function test_both_connections_must_be_redis_queue_connections()
    {
        $this->assertRefused('The [sync] connection is not a configured Redis queue connection.', 'sync', 'default', 'redis', 'low');
        $this->assertRefused('The [missing] connection is not a configured Redis queue connection.', 'redis', 'default', 'missing', 'low');
    }

    public function test_queues_must_be_plain_queue_names()
    {
        foreach (['', 'high,low', 'with space', 'default:delayed', 'default:reserved', 'default:notify', str_repeat('a', 256)] as $queue) {
            $this->assertRefused("The queue [{$queue}] is not a plain queue name.", 'redis', 'default', 'redis', $queue);
            $this->assertRefused("The queue [{$queue}] is not a plain queue name.", 'redis', $queue, 'redis', 'default');
        }
    }

    public function test_the_source_and_limit_must_be_valid()
    {
        $this->assertRefused('The source must be "ready", "delayed" or "both".', 'redis', 'default', 'redis', 'low', ['source' => 'reserved']);
        $this->assertRefused('The limit must be between 1 and 10000.', 'redis', 'default', 'redis', 'low', ['limit' => 0]);
        $this->assertRefused('The limit must be between 1 and 10000.', 'redis', 'default', 'redis', 'low', ['limit' => 10001]);
    }

    /**
     * Assert the given move is refused with the given message.
     *
     * @param  string  $message
     * @param  mixed  ...$move
     * @return void
     */
    protected function assertRefused($message, ...$move)
    {
        try {
            $this->mover()->move(...$move);
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());

            return;
        }

        $this->fail('The move was not refused.');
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
     * Get the job mover instance.
     *
     * @return \Laravel\Horizon\JobMover
     */
    protected function mover()
    {
        return app(JobMover::class);
    }

    /**
     * Get the job IDs of the given raw payloads.
     *
     * @param  array  $payloads
     * @return array
     */
    protected function ids(array $payloads)
    {
        return array_map(fn ($payload) => json_decode($payload, true)['id'], array_values($payloads));
    }
}
