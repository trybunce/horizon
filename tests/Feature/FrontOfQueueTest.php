<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobPushed;
use Laravel\Horizon\Tests\IntegrationTest;

class FrontOfQueueTest extends IntegrationTest
{
    public function test_jobs_pushed_on_front_are_placed_at_the_head_of_the_queue()
    {
        $back = Queue::push(new Jobs\FrontOfQueueJob);
        $front = Queue::push((new Jobs\FrontOfQueueJob)->onFront());
        $raw = Queue::connection('redis')->pushRawOnFront(json_encode([
            'uuid' => 'raw-job', 'id' => 'raw-job', 'displayName' => 'RawJob', 'job' => 'RawJob', 'data' => [], 'attempts' => 0,
        ]));

        $this->assertSame([$raw, $front, $back], $this->queuedJobIds());
        $this->assertSame(3, Redis::connection()->llen($this->queueKey().':notify'));
    }

    public function test_dispatched_jobs_can_be_pushed_on_front()
    {
        $back = Queue::push(new Jobs\FrontOfQueueJob);

        Jobs\FrontOfQueueJob::dispatch()->onFront();

        $ids = $this->queuedJobIds();

        $this->assertCount(2, $ids);
        $this->assertSame($back, $ids[1]);
    }

    public function test_jobs_pushed_on_front_keep_their_arguments()
    {
        $id = Queue::push((new Jobs\FrontOfQueueJob(42))->onFront());

        $arguments = json_decode(app(JobRepository::class)->getJobs([$id])->first()->arguments, true);

        $this->assertSame(42, $arguments['orderId']);
    }

    public function test_jobs_pushed_on_front_fire_the_pending_and_pushed_events()
    {
        Event::fake([JobPending::class, JobPushed::class]);

        $id = Queue::push((new Jobs\FrontOfQueueJob)->onFront());

        Event::assertDispatched(JobPending::class, fn ($event) => $event->payload->id() === $id && $event->queue === 'default');
        Event::assertDispatched(JobPushed::class, fn ($event) => $event->payload->id() === $id && $event->queue === 'default');
    }

    public function test_delayed_jobs_ignore_the_front_flag()
    {
        $back = Queue::push(new Jobs\FrontOfQueueJob);
        $delayed = Queue::later(0, (new Jobs\FrontOfQueueJob)->onFront());

        $this->assertSame([$back], $this->queuedJobIds());

        // Once it is due, the delayed job joins the back of the queue...
        $this->assertSame($back, Queue::connection('redis')->pop()->getJobId());
        $this->assertSame([$delayed], $this->queuedJobIds());
    }

    /**
     * Get the IDs of the jobs waiting on the default queue, from head to tail.
     *
     * @return array<int, string>
     */
    protected function queuedJobIds()
    {
        return collect(Redis::connection()->lrange($this->queueKey(), 0, -1))
            ->map(fn ($payload) => json_decode($payload, true)['uuid'])
            ->all();
    }

    /**
     * Get the Redis key of the default queue.
     *
     * @return string
     */
    protected function queueKey()
    {
        return (function () {
            return method_exists($this, 'getQueueRedisKey')
                ? $this->getQueueRedisKey('default')
                : $this->getQueue('default');
        })->call(Queue::connection('redis'));
    }
}
