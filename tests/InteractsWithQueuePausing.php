<?php

namespace Laravel\Horizon\Tests;

use Illuminate\Queue\QueueManager;

trait InteractsWithQueuePausing
{
    /**
     * Store paused queues in the Redis cache so they can be paused.
     *
     * @return void
     */
    protected function useRedisCacheForQueuePausing()
    {
        if (! method_exists(QueueManager::class, 'pause')) {
            $this->markTestSkipped('Queue pausing requires Laravel 12.40 or later.');
        }

        $this->app['config']->set('cache.default', 'redis');
        $this->app['config']->set('cache.prefix', 'horizon-queue-pausing-tests:');

        $this->resumeTestQueues();

        $this->beforeApplicationDestroyed(fn () => $this->resumeTestQueues());
    }

    /**
     * Skip the test when the framework can not pause all queues.
     *
     * @return void
     */
    protected function requirePausingAllQueues()
    {
        if (! method_exists(QueueManager::class, 'pauseAll')) {
            $this->markTestSkipped('Pausing all queues requires Laravel 13.25 or later.');
        }
    }

    /**
     * Remove the paused state of every queue used by the tests.
     *
     * @return void
     */
    protected function resumeTestQueues()
    {
        foreach (['default', 'emails', 'reports', 'first', 'second'] as $queue) {
            $this->app['queue']->resume('redis', $queue);
        }

        if (method_exists($this->app['queue'], 'resumeAll')) {
            $this->app['queue']->resumeAll();
        }
    }
}
