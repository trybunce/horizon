<?php

namespace Laravel\Horizon\Tests\Controller;

use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\InteractsWithQueuePausing;
use Laravel\Horizon\WaitTimeCalculator;
use Mockery;

class QueuePauseControllerTest extends ControllerTest
{
    use InteractsWithQueuePausing;

    public function test_a_queue_can_be_paused_and_resumed()
    {
        $this->useRedisCacheForQueuePausing();

        $this->actingAs(new Fakes\User)
            ->post('/horizon/api/queues/redis/default/pause')
            ->assertNoContent();

        $this->assertTrue(app('queue')->isPaused('redis', 'default'));

        $this->actingAs(new Fakes\User)
            ->delete('/horizon/api/queues/redis/default/pause')
            ->assertNoContent();

        $this->assertFalse(app('queue')->isPaused('redis', 'default'));
    }

    public function test_every_queue_of_a_group_is_paused_and_resumed()
    {
        $this->useRedisCacheForQueuePausing();

        $this->actingAs(new Fakes\User)
            ->post('/horizon/api/queues/redis/emails,reports/pause')
            ->assertNoContent();

        $this->assertTrue(app('queue')->isPaused('redis', 'emails'));
        $this->assertTrue(app('queue')->isPaused('redis', 'reports'));

        $this->actingAs(new Fakes\User)
            ->delete('/horizon/api/queues/redis/emails,reports/pause')
            ->assertNoContent();

        $this->assertFalse(app('queue')->isPaused('redis', 'emails'));
        $this->assertFalse(app('queue')->isPaused('redis', 'reports'));
    }

    public function test_pausing_conflicts_when_it_is_unsupported()
    {
        $this->app['config']->set('cache.default', 'array');

        $this->actingAs(new Fakes\User)
            ->post('/horizon/api/queues/redis/default/pause')
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Queue pausing is not supported in this environment.']);

        $this->actingAs(new Fakes\User)
            ->delete('/horizon/api/queues/redis/default/pause')
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Queue pausing is not supported in this environment.']);
    }

    public function test_connections_must_be_configured_redis_connections()
    {
        $this->useRedisCacheForQueuePausing();

        $this->actingAs(new Fakes\User)
            ->post('/horizon/api/queues/missing/default/pause')
            ->assertStatus(422);

        $this->actingAs(new Fakes\User)
            ->delete('/horizon/api/queues/sync/default/pause')
            ->assertStatus(422);
    }

    public function test_queue_names_must_be_plain_names()
    {
        $this->useRedisCacheForQueuePausing();

        $this->actingAs(new Fakes\User)
            ->post('/horizon/api/queues/redis/emails,,reports/pause')
            ->assertStatus(422);

        $this->actingAs(new Fakes\User)
            ->post('/horizon/api/queues/redis/'.rawurlencode('email s').'/pause')
            ->assertStatus(422);
    }

    public function test_workload_reports_paused_queues()
    {
        $this->useRedisCacheForQueuePausing();

        $wait = Mockery::mock(WaitTimeCalculator::class);
        $wait->shouldReceive('calculate')->andReturn([
            'redis:default' => 0,
            'redis:emails,reports' => 0,
            'redis:first,second' => 0,
        ]);
        $wait->shouldReceive('calculateTimeToClear')->andReturn(0);
        $wait->shouldReceive('actualWaitFor')->andReturn(null);
        $wait->shouldReceive('expectedWaitFor')->andReturn(null);
        $this->app->instance(WaitTimeCalculator::class, $wait);

        app('queue')->pause('redis', 'default');
        app('queue')->pause('redis', 'emails');
        app('queue')->pause('redis', 'first');
        app('queue')->pause('redis', 'second');

        $workload = collect($this->actingAs(new Fakes\User)->get('/horizon/api/workload')->json())->keyBy('name');

        $this->assertSame('redis', $workload['default']['connection']);
        $this->assertTrue($workload['default']['paused']);

        $this->assertFalse($workload['emails,reports']['paused']);
        $this->assertSame(
            ['emails' => true, 'reports' => false],
            collect($workload['emails,reports']['split_queues'])->pluck('paused', 'name')->all()
        );

        $this->assertTrue($workload['first,second']['paused']);
    }

    public function test_stats_report_whether_queue_pausing_is_supported()
    {
        $this->app['config']->set('cache.default', 'array');

        $this->actingAs(new Fakes\User)
            ->get('/horizon/api/stats')
            ->assertJson(['queuePausingSupported' => false]);

        $this->useRedisCacheForQueuePausing();

        $this->actingAs(new Fakes\User)
            ->get('/horizon/api/stats')
            ->assertJson(['queuePausingSupported' => true]);
    }

    public function test_stats_report_when_all_queues_are_paused()
    {
        $this->requirePausingAllQueues();
        $this->useRedisCacheForQueuePausing();

        $this->actingAs(new Fakes\User)
            ->get('/horizon/api/stats')
            ->assertJson(['allQueuesPaused' => false]);

        app('queue')->pauseAll();

        $this->actingAs(new Fakes\User)
            ->get('/horizon/api/stats')
            ->assertJson(['allQueuesPaused' => true]);
    }

    public function test_pausing_all_queues_can_be_lifted_without_resuming_single_queues()
    {
        $this->requirePausingAllQueues();
        $this->useRedisCacheForQueuePausing();

        app('queue')->pause('redis', 'emails');
        app('queue')->pauseAll();

        $this->actingAs(new Fakes\User)
            ->delete('/horizon/api/queues/pause')
            ->assertNoContent();

        $this->assertFalse(app('queue')->isPaused('redis', 'default'));
        $this->assertTrue(app('queue')->isPaused('redis', 'emails'));
    }

    public function test_lifting_the_pause_of_all_queues_conflicts_when_it_is_unsupported()
    {
        $this->app['config']->set('cache.default', 'array');

        $this->actingAs(new Fakes\User)
            ->delete('/horizon/api/queues/pause')
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Pausing all queues is not supported in this environment.']);
    }

    public function test_resuming_horizon_lifts_the_pause_of_all_queues()
    {
        $this->requirePausingAllQueues();
        $this->useRedisCacheForQueuePausing();

        $masters = Mockery::mock(MasterSupervisorRepository::class);
        $masters->shouldReceive('names')->andReturn(['web-1-abcd']);
        $this->app->instance(MasterSupervisorRepository::class, $masters);

        app('queue')->pause('redis', 'emails');
        app('queue')->pauseAll();

        $this->actingAs(new Fakes\User)
            ->delete('/horizon/api/pause')
            ->assertNoContent();

        $this->assertFalse(app('queue')->isPaused('redis', 'default'));
        $this->assertTrue(app('queue')->isPaused('redis', 'emails'));
    }
}
