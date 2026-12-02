<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Connectors\RedisConnector;
use Laravel\Horizon\RedisQueue;
use Laravel\Horizon\Tests\IntegrationTest;
use Laravel\Horizon\Worker;
use Symfony\Component\Process\Process;

class MultiQueueBlockingTest extends IntegrationTest
{
    public function test_a_job_pushed_to_the_second_queue_is_picked_up_while_blocking()
    {
        $elapsed = $this->workWhilePushingLater('first,second', 'second');

        $this->assertSame(0, $this->pendingJobs('second'));
        $this->assertLessThan(4, $elapsed);
    }

    public function test_cluster_connections_poll_every_queue_while_blocking()
    {
        $this->pretendRedisIsClustered();

        $elapsed = $this->workWhilePushingLater('first,second', 'second');

        $this->assertSame(0, $this->pendingJobs('second'));
        $this->assertLessThan(4, $elapsed);
    }

    public function test_a_single_queue_still_blocks_until_a_job_is_pushed()
    {
        $elapsed = $this->workWhilePushingLater('first', 'first');

        $this->assertSame(0, $this->pendingJobs('first'));
        $this->assertLessThan(4, $elapsed);
    }

    /**
     * Run the next job on the given queues while another process pushes a job half a second later.
     *
     * @param  string  $queues
     * @param  string  $pushTo
     * @return float
     */
    protected function workWhilePushingLater($queues, $pushTo)
    {
        $process = new Process([PHP_BINARY, 'push-job.php', $pushTo, '500'], dirname(__DIR__));
        $process->start();

        $startedAt = microtime(true);

        Worker::fromWorker(app('queue.worker'))->runNextJob('redis', $queues, $this->workerOptions());

        $elapsed = microtime(true) - $startedAt;

        $process->wait();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

        return $elapsed;
    }

    /**
     * Make the Redis queue wait for jobs the way it does on a Redis Cluster connection.
     *
     * @return void
     */
    protected function pretendRedisIsClustered()
    {
        $this->assertFalse(app('queue')->connected('redis'));

        app('queue')->addConnector('redis', fn () => new class(app('redis')) extends RedisConnector
        {
            public function connect(array $config)
            {
                return new class($this->redis, $config['queue'], $config['connection'] ?? $this->connection, $config['retry_after'] ?? 60, $config['block_for'] ?? null) extends RedisQueue
                {
                    protected function usesRedisCluster()
                    {
                        return true;
                    }
                };
            }
        });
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

    /**
     * Configure the environment.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('queue.connections.redis.block_for', 5);
    }
}
