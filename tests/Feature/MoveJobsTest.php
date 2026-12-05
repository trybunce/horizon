<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Tests\IntegrationTest;

class MoveJobsTest extends IntegrationTest
{
    public function test_ready_jobs_are_moved_head_first_onto_the_back_of_the_target_queue()
    {
        $first = Queue::push(new Jobs\BasicJob);
        $second = Queue::push(new Jobs\BasicJob);
        $third = Queue::push(new Jobs\BasicJob);
        $waiting = Queue::push(new Jobs\BasicJob, '', 'low');

        $moved = Queue::connection('redis')->moveReady('default', 'low', 2);

        $this->assertSame([$first, $second], $this->ids($moved));
        $this->assertSame([$third], $this->ids($this->ready('default')));
        $this->assertSame([$waiting, $first, $second], $this->ids($this->ready('low')));
    }

    public function test_moving_ready_jobs_keeps_the_notification_lists_in_step()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob, '', 'low');

        Queue::connection('redis')->moveReady('default', 'low', 10);

        $this->assertSame(0, Redis::connection()->llen('queues:default:notify'));
        $this->assertSame(3, Redis::connection()->llen('queues:low:notify'));
    }

    public function test_no_more_ready_jobs_are_moved_than_are_waiting()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $this->assertSame([$id], $this->ids(Queue::connection('redis')->moveReady('default', 'low', 5)));
        $this->assertSame([], Queue::connection('redis')->moveReady('default', 'low', 5));
        $this->assertSame([], Queue::connection('redis')->moveReady('low', 'default', 0));
        $this->assertSame(1, Redis::connection()->llen('queues:low'));
    }

    /**
     * Get the raw payloads waiting on the given queue.
     *
     * @param  string  $queue
     * @return array
     */
    protected function ready($queue)
    {
        return Redis::connection()->lrange('queues:'.$queue, 0, -1);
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
