<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\RedisQueue;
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

    public function test_only_the_given_ready_payloads_are_moved_in_the_given_order()
    {
        $first = Queue::push(new Jobs\BasicJob);
        $second = Queue::push(new Jobs\BasicJob);
        $third = Queue::push(new Jobs\BasicJob);

        [$one, $two, $three] = $this->ready('default');

        $moved = Queue::connection('redis')->moveReady('default', 'low', [$one, $three, 'missing']);

        $this->assertSame([$first, $third], $this->ids($moved));
        $this->assertSame([$second], $this->ids($this->ready('default')));
        $this->assertSame([$first, $third], $this->ids($this->ready('low')));
        $this->assertSame(1, Redis::connection()->llen('queues:default:notify'));
        $this->assertSame(2, Redis::connection()->llen('queues:low:notify'));
    }

    public function test_moving_a_ready_payload_removes_exactly_one_occurrence()
    {
        Queue::push(new Jobs\BasicJob);

        [$payload] = $this->ready('default');

        Redis::connection()->rpush('queues:default', $payload);

        $this->assertSame([$payload], Queue::connection('redis')->moveReady('default', 'low', [$payload]));
        $this->assertSame([$payload], $this->ready('default'));
        $this->assertSame([$payload], $this->ready('low'));
    }

    public function test_delayed_jobs_are_moved_soonest_first_keeping_their_run_time()
    {
        $later = Queue::later(300, new Jobs\BasicJob);
        $soon = Queue::later(60, new Jobs\BasicJob);
        $soonest = Queue::later(30, new Jobs\BasicJob);

        $scores = $this->delayed('default');

        $moved = Queue::connection('redis')->moveDelayed('default', 'low', 2);

        $this->assertSame([$soonest, $soon], $this->ids($moved));
        $this->assertSame([$later], $this->ids(array_keys($this->delayed('default'))));
        $this->assertEquals(array_slice($scores, 0, 2, true), $this->delayed('low'));
        $this->assertSame(0, Redis::connection()->llen('queues:low'));
        $this->assertSame(0, Redis::connection()->llen('queues:low:notify'));
    }

    public function test_no_more_delayed_jobs_are_moved_than_are_waiting()
    {
        $id = Queue::later(60, new Jobs\BasicJob);

        $this->assertSame([$id], $this->ids(Queue::connection('redis')->moveDelayed('default', 'low', 5)));
        $this->assertSame([], Queue::connection('redis')->moveDelayed('default', 'low', 5));
        $this->assertSame([], Queue::connection('redis')->moveDelayed('low', 'default', 0));
    }

    public function test_only_the_given_delayed_payloads_are_moved()
    {
        $first = Queue::later(30, new Jobs\BasicJob);
        $second = Queue::later(60, new Jobs\BasicJob);

        $scores = $this->delayed('default');
        $payloads = array_keys($scores);

        $moved = Queue::connection('redis')->moveDelayed('default', 'low', [$payloads[1], 'missing']);

        $this->assertSame([$second], $this->ids($moved));
        $this->assertSame([$first], $this->ids(array_keys($this->delayed('default'))));
        $this->assertEquals([$payloads[1] => $scores[$payloads[1]]], $this->delayed('low'));
    }

    public function test_ready_jobs_are_copied_then_removed_one_by_one_on_a_cluster()
    {
        $first = Queue::push(new Jobs\BasicJob);
        $second = Queue::push(new Jobs\BasicJob);
        $third = Queue::push(new Jobs\BasicJob);
        $waiting = Queue::push(new Jobs\BasicJob, '', 'low');

        $commands = $this->commandsRun(function () use (&$moved) {
            $moved = $this->clusteredQueue()->moveReady('default', 'low', 2);
        });

        $this->assertNotContains('eval', $commands);
        $this->assertSame([$first, $second], $this->ids($moved));
        $this->assertSame([$third], $this->ids($this->ready('default')));
        $this->assertSame([$waiting, $first, $second], $this->ids($this->ready('low')));
        $this->assertSame(1, Redis::connection()->llen('queues:default:notify'));
        $this->assertSame(3, Redis::connection()->llen('queues:low:notify'));
    }

    public function test_ready_jobs_are_moved_onto_a_queue_of_another_connection()
    {
        $this->requireSecondaryConnection();

        $first = Queue::push(new Jobs\BasicJob);
        $second = Queue::push(new Jobs\BasicJob);

        $moved = Queue::connection('redis')->moveReady('default', 'low', 10, Queue::connection('secondary'));

        $this->assertSame([$first, $second], $this->ids($moved));
        $this->assertSame(0, Queue::connection('redis')->readyNow('default'));
        $this->assertSame([$first, $second], $this->ids(Queue::connection('secondary')->readyPayloads('low', 0, -1)));
        $this->assertSame(0, Redis::connection()->llen('queues:low'));
    }

    public function test_jobs_are_moved_onto_the_key_the_target_connection_resolves()
    {
        $target = new class(app('redis'), 'default', 'default') extends RedisQueue
        {
            protected function queueKey($queue)
            {
                return 'queues:forwarded-'.$queue;
            }
        };

        $ready = Queue::push(new Jobs\BasicJob);
        $delayed = Queue::later(60, new Jobs\BasicJob);

        Queue::connection('redis')->moveReady('default', 'low', 10, $target);
        Queue::connection('redis')->moveDelayed('default', 'low', 10, $target);

        $this->assertSame([$ready], $this->ids($this->ready('forwarded-low')));
        $this->assertSame([$delayed], $this->ids(array_keys($this->delayed('forwarded-low'))));
        $this->assertSame(1, Redis::connection()->llen('queues:forwarded-low:notify'));
        $this->assertSame(0, Redis::connection()->exists('queues:low', 'queues:low:delayed'));
    }

    public function test_the_copy_is_removed_again_when_the_ready_job_left_the_source_queue()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob, '', 'low');

        [$payload] = $this->ready('default');

        Redis::connection()->del('queues:default');

        $commands = $this->commandsRun(function () use ($payload) {
            $this->assertSame([], $this->clusteredQueue()->moveReady('default', 'low', [$payload]));
        });

        $this->assertSame(['rpush', 'rpush', 'lrem', 'lrem', 'lpop'], $commands);
        $this->assertCount(1, $this->ready('low'));
        $this->assertNotContains($payload, $this->ready('low'));
        $this->assertSame(1, Redis::connection()->llen('queues:low:notify'));
    }

    public function test_delayed_jobs_are_copied_then_removed_one_by_one_on_a_cluster()
    {
        $later = Queue::later(300, new Jobs\BasicJob);
        $soon = Queue::later(60, new Jobs\BasicJob);

        $scores = $this->delayed('default');

        $commands = $this->commandsRun(function () use (&$moved) {
            $moved = $this->clusteredQueue()->moveDelayed('default', 'low', 1);
        });

        $this->assertNotContains('eval', $commands);
        $this->assertSame([$soon], $this->ids($moved));
        $this->assertSame([$later], $this->ids(array_keys($this->delayed('default'))));
        $this->assertEquals(array_slice($scores, 0, 1, true), $this->delayed('low'));
    }

    public function test_delayed_jobs_are_moved_onto_a_queue_of_another_connection()
    {
        $this->requireSecondaryConnection();

        $id = Queue::later(60, new Jobs\BasicJob);

        $scores = $this->delayed('default');

        $moved = Queue::connection('redis')->moveDelayed('default', 'low', array_keys($scores), Queue::connection('secondary'));

        $this->assertSame([$id], $this->ids($moved));
        $this->assertSame([], $this->delayed('default'));
        $this->assertEquals($scores, Redis::connection('secondary')->zrange('queues:low:delayed', 0, -1, ['withscores' => true]));
    }

    public function test_delayed_jobs_stay_put_when_the_target_connection_shares_their_keys()
    {
        if (! config('queue.connections.mirror')) {
            $this->markTestSkipped('The mirror connection is a standalone Redis connection.');
        }

        $ready = Queue::push(new Jobs\BasicJob);
        $delayed = Queue::later(60, new Jobs\BasicJob);

        $this->assertSame([], Queue::connection('redis')->moveDelayed('default', 'default', 10, Queue::connection('mirror')));
        Queue::connection('redis')->moveReady('default', 'default', 10, Queue::connection('mirror'));

        $this->assertSame([$delayed], $this->ids(array_keys($this->delayed('default'))));
        $this->assertSame([$ready], $this->ids($this->ready('default')));
    }

    public function test_delayed_payloads_that_are_no_longer_delayed_are_not_copied()
    {
        $commands = $this->commandsRun(function () {
            $this->assertSame([], $this->clusteredQueue()->moveDelayed('default', 'low', ['missing']));
        });

        $this->assertSame(['zscore'], $commands);
        $this->assertSame([], $this->delayed('low'));
    }

    public function test_jobs_are_never_moved_onto_the_queue_they_wait_on()
    {
        $ready = [Queue::push(new Jobs\BasicJob), Queue::push(new Jobs\BasicJob)];
        $delayed = Queue::later(60, new Jobs\BasicJob);

        foreach ([Queue::connection('redis'), $this->clusteredQueue()] as $queue) {
            $this->assertSame([], $queue->moveReady('default', 'default', 10));
            $this->assertSame([], $queue->moveDelayed('default', 'default', 10));
            $this->assertSame([], $queue->moveDelayed('default', 'default', array_keys($this->delayed('default'))));
        }

        $this->assertSame($ready, $this->ids($this->ready('default')));
        $this->assertSame([$delayed], $this->ids(array_keys($this->delayed('default'))));
    }

    /**
     * Get the names of the Redis commands the given callback runs on the default connection.
     *
     * @param  callable  $callback
     * @return array
     */
    protected function commandsRun(callable $callback)
    {
        $commands = [];

        Redis::connection()->setEventDispatcher(app('events'));

        Event::listen(CommandExecuted::class, function ($event) use (&$commands) {
            $commands[] = strtolower($event->command);
        });

        try {
            $callback();
        } finally {
            Redis::connection()->unsetEventDispatcher();
        }

        return $commands;
    }

    /**
     * Get a Redis queue that moves jobs the way it does on a Redis Cluster connection.
     *
     * @return \Laravel\Horizon\RedisQueue
     */
    protected function clusteredQueue()
    {
        return new class(app('redis'), 'default', 'default') extends RedisQueue
        {
            protected function usesRedisCluster()
            {
                return true;
            }
        };
    }

    /**
     * Skip the test unless the "secondary" Redis queue connection is configured.
     *
     * @return void
     */
    protected function requireSecondaryConnection()
    {
        if (! config('queue.connections.secondary')) {
            $this->markTestSkipped('The secondary connection is a standalone Redis connection.');
        }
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

        if (getenv('REDIS_CLUSTER_HOSTS_AND_PORTS')) {
            return;
        }

        // A second connection to the same database, whose keys do not overlap with the default connection...
        $app['config']->set('database.redis.secondary', array_merge(
            $app['config']->get('database.redis.default'), ['prefix' => 'secondary_']
        ));

        $app['config']->set('queue.connections.secondary', [
            'driver' => 'redis', 'connection' => 'secondary', 'queue' => 'default',
        ]);

        // And a second connection whose keys are the very keys of the default connection...
        $app['config']->set('database.redis.mirror', $app['config']->get('database.redis.default'));

        $app['config']->set('queue.connections.mirror', [
            'driver' => 'redis', 'connection' => 'mirror', 'queue' => 'default',
        ]);
    }

    /**
     * Get the raw payloads delayed on the given queue, with the time they become available.
     *
     * @param  string  $queue
     * @return array
     */
    protected function delayed($queue)
    {
        return Redis::connection()->zrange('queues:'.$queue.':delayed', 0, -1, ['withscores' => true]);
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
