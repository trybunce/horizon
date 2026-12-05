<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use Laravel\Horizon\JobMover;
use Laravel\Horizon\Tests\IntegrationTest;

class JobMoverTest extends IntegrationTest
{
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
