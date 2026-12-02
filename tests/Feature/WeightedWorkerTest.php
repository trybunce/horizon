<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Tests\IntegrationTest;
use Laravel\Horizon\WeightedQueueOrder;
use Laravel\Horizon\Worker;

class WeightedWorkerTest extends IntegrationTest
{
    public function test_horizon_work_processes_queues_in_weighted_order()
    {
        // The weights split [0, 4) into high [0, 1) and low [1, 4), so 0.5 * 4 = 2 picks "low" first...
        $this->app->instance(WeightedQueueOrder::class, new WeightedQueueOrder(fn () => 0.5));

        Queue::push(new Jobs\BasicJob, '', 'high');
        Queue::push(new Jobs\BasicJob, '', 'low');

        $this->artisan('horizon:work', [
            'connection' => 'redis',
            '--queue' => 'high,low',
            '--weights' => 'high:1,low:3',
            '--once' => true,
        ])->run();

        $this->assertSame(1, $this->pendingJobs('high'));
        $this->assertSame(0, $this->pendingJobs('low'));
        $this->assertNotInstanceOf(Worker::class, app('queue.worker'));
    }

    public function test_horizon_work_without_weights_processes_queues_from_left_to_right()
    {
        // A weighted draw with this number would pick the last queue first...
        $this->app->instance(WeightedQueueOrder::class, new WeightedQueueOrder(fn () => 0.99));

        Queue::push(new Jobs\BasicJob, '', 'high');
        Queue::push(new Jobs\BasicJob, '', 'low');

        $this->artisan('horizon:work', [
            'connection' => 'redis',
            '--queue' => 'high,low',
            '--once' => true,
        ])->run();

        $this->assertSame(0, $this->pendingJobs('high'));
        $this->assertSame(1, $this->pendingJobs('low'));
    }

    /**
     * Get the number of jobs waiting on the given queue.
     *
     * @param  string  $queue
     * @return int
     */
    protected function pendingJobs($queue)
    {
        return Queue::connection('redis')->readyNow($queue);
    }
}
