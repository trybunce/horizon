<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Laravel\Horizon\QueuePauser;
use Laravel\Horizon\Tests\IntegrationTest;
use Laravel\Horizon\Tests\InteractsWithQueuePausing;
use Mockery;

class QueuePauserTest extends IntegrationTest
{
    use InteractsWithQueuePausing;

    public function test_pausing_is_supported_with_a_shared_cache_store()
    {
        $this->useRedisCacheForQueuePausing();

        $this->assertTrue(app(QueuePauser::class)->supported());
    }

    public function test_pausing_is_unsupported_without_the_framework_api()
    {
        $this->app['config']->set('cache.default', 'redis');

        $this->assertFalse((new QueuePauser(Mockery::mock(QueueFactory::class)))->supported());
    }

    public function test_pausing_is_unsupported_with_an_array_or_null_cache_store()
    {
        $this->app['config']->set('cache.default', 'array');

        $this->assertFalse(app(QueuePauser::class)->supported());

        $this->app['config']->set('cache.stores.none', ['driver' => 'null']);
        $this->app['config']->set('cache.default', 'none');

        $this->assertFalse(app(QueuePauser::class)->supported());
    }

    public function test_every_queue_of_a_group_is_paused_and_resumed()
    {
        $this->useRedisCacheForQueuePausing();

        $pauser = app(QueuePauser::class);

        $pauser->pause('redis', 'emails,reports');

        $this->assertTrue(app('queue')->isPaused('redis', 'emails'));
        $this->assertTrue(app('queue')->isPaused('redis', 'reports'));
        $this->assertTrue($pauser->isPaused('redis', 'emails,reports'));
        $this->assertFalse(app('queue')->isPaused('redis', 'default'));

        $pauser->resume('redis', 'emails,reports');

        $this->assertFalse(app('queue')->isPaused('redis', 'emails'));
        $this->assertFalse(app('queue')->isPaused('redis', 'reports'));
        $this->assertFalse($pauser->isPaused('redis', 'emails,reports'));
    }

    public function test_a_group_is_paused_only_when_all_of_its_queues_are_paused()
    {
        $this->useRedisCacheForQueuePausing();

        $pauser = app(QueuePauser::class);

        $pauser->pause('redis', 'emails');

        $this->assertTrue($pauser->isPaused('redis', 'emails'));
        $this->assertFalse($pauser->isPaused('redis', 'emails,reports'));

        $pauser->pause('redis', 'reports');

        $this->assertTrue($pauser->isPaused('redis', 'emails,reports'));
    }

    public function test_pausing_all_queues_is_detected_and_can_be_lifted()
    {
        $this->requirePausingAllQueues();
        $this->useRedisCacheForQueuePausing();

        $pauser = app(QueuePauser::class);

        $pauser->pause('redis', 'emails');

        $this->assertTrue($pauser->supportsPausingAll());
        $this->assertFalse($pauser->allPaused());

        app('queue')->pauseAll();

        $this->assertTrue($pauser->allPaused());

        $pauser->resumeAll();

        $this->assertFalse($pauser->allPaused());
        $this->assertTrue($pauser->isPaused('redis', 'emails'));
        $this->assertFalse($pauser->isPaused('redis', 'reports'));
    }

    public function test_pausing_all_queues_is_unsupported_with_an_array_cache_store()
    {
        $this->app['config']->set('cache.default', 'array');

        $this->assertFalse(app(QueuePauser::class)->supportsPausingAll());
        $this->assertFalse(app(QueuePauser::class)->allPaused());
    }
}
