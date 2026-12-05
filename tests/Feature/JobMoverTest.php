<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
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
