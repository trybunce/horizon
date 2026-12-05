<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\ConditionallyFailingJob;

class MoveJobsControllerTest extends ControllerTest
{
    use CapturesJobLogs;

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);
    }

    public function test_jobs_can_be_moved_onto_another_queue()
    {
        Queue::push(new BasicJob);
        Queue::push(new ConditionallyFailingJob);
        Queue::later(60, new ConditionallyFailingJob);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/redis/default/move', [
                'to_queue' => 'low', 'source' => 'both', 'name' => 'conditionally', 'limit' => 10,
            ])
            ->assertOk()
            ->assertJson(['moved' => 2, 'skipped' => 0, 'dry_run' => false]);

        $this->assertSame(1, Redis::connection()->llen('queues:default'));
        $this->assertSame(1, Redis::connection()->llen('queues:low'));
        $this->assertSame(1, Redis::connection()->zcard('queues:low:delayed'));
    }

    public function test_the_given_jobs_can_be_moved()
    {
        $id = Queue::push(new BasicJob);
        Queue::push(new BasicJob);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/redis/default/move', ['to_queue' => 'low', 'ids' => [$id, 'missing']])
            ->assertOk()
            ->assertJson(['moved' => 1, 'skipped' => 1, 'dry_run' => false]);
    }

    public function test_an_empty_selection_of_jobs_moves_nothing()
    {
        Queue::push(new BasicJob);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/redis/default/move', ['to_queue' => 'low', 'ids' => []])
            ->assertOk()
            ->assertJson(['moved' => 0, 'skipped' => 0]);

        $this->assertSame(1, Redis::connection()->llen('queues:default'));
    }

    public function test_a_dry_run_previews_the_move()
    {
        $id = Queue::push(new BasicJob);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/redis/default/move', ['to_queue' => 'low', 'dry_run' => true])
            ->assertOk()
            ->assertJson([
                'moved' => 1,
                'skipped' => 0,
                'dry_run' => true,
                'sample' => [['id' => $id, 'name' => BasicJob::class, 'source' => 'ready']],
            ]);

        $this->assertSame(1, Redis::connection()->llen('queues:default'));
    }

    public function test_the_response_tells_when_no_supervisor_works_the_target_queue()
    {
        config([
            'horizon.env' => 'production',
            'horizon.defaults' => [],
            'horizon.environments' => [
                'production' => [
                    'supervisor-1' => ['connection' => 'redis', 'queue' => ['default', 'low'], 'maxProcesses' => 1],
                ],
            ],
        ]);

        Queue::push(new BasicJob);
        Queue::push(new BasicJob);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/redis/default/move', ['to_queue' => 'low', 'limit' => 1])
            ->assertOk()
            ->assertJson(['moved' => 1, 'unserved' => false]);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/redis/default/move', ['to_queue' => 'nowhere', 'dry_run' => true])
            ->assertOk()
            ->assertJson(['moved' => 1, 'dry_run' => true, 'unserved' => true]);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/redis/default/move', ['to_queue' => 'nowhere'])
            ->assertOk()
            ->assertJson(['moved' => 1, 'unserved' => true]);
    }

    public function test_the_queues_jobs_may_be_moved_to_are_listed()
    {
        config([
            'horizon.env' => 'production',
            'horizon.defaults' => [],
            'horizon.environments' => [
                'production' => [
                    'supervisor-1' => ['connection' => 'redis', 'queue' => ['default', 'low'], 'maxProcesses' => 1],
                    'supervisor-2' => ['connection' => 'redis-long', 'queue' => ['reports'], 'maxProcesses' => 1],
                ],
            ],
            'queue.connections.redis-long' => array_merge(config('queue.connections.redis'), ['retry_after' => 600]),
        ]);

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/queues/move-targets')->assertOk();

        $this->assertContains('redis-long', $response->json('connections'));
        $this->assertNotContains('sync', $response->json('connections'));
        $this->assertSame([
            ['connection' => 'redis', 'queue' => 'default'],
            ['connection' => 'redis', 'queue' => 'low'],
            ['connection' => 'redis-long', 'queue' => 'reports'],
        ], $response->json('queues'));
    }

    public function test_moves_are_logged_with_the_dashboard_user()
    {
        Queue::push(new BasicJob);

        $this->actingAs((new Fakes\User)->forceFill(['id' => 7]))
            ->postJson('/horizon/api/queues/redis/default/move', ['to_queue' => 'low'])
            ->assertOk();

        $record = $this->recordFor('queue.jobs_moved');

        $this->assertSame('dashboard', $record['context']['origin']);
        $this->assertSame(7, $record['context']['user']);
    }

    public function test_jobs_can_not_be_moved_onto_the_queue_they_wait_on()
    {
        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/redis/default/move', ['to_queue' => 'default'])
            ->assertStatus(422)
            ->assertJson(['message' => 'The jobs can not be moved onto the queue they wait on.']);
    }

    public function test_both_connections_must_be_redis_queue_connections()
    {
        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/sync/default/move', ['to_queue' => 'low', 'to_connection' => 'redis'])
            ->assertStatus(422);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/redis/default/move', ['to_queue' => 'low', 'to_connection' => 'missing'])
            ->assertStatus(422);
    }

    public function test_the_move_must_be_valid()
    {
        foreach ([
            ['to_queue' => 'default:delayed'],
            ['to_queue' => 'high,low'],
            ['to_queue' => ''],
            ['to_queue' => 'low', 'source' => 'reserved'],
            ['to_queue' => 'low', 'limit' => 0],
            ['to_queue' => 'low', 'limit' => 10001],
            ['to_queue' => 'low', 'ids' => 'abc'],
        ] as $move) {
            $this->actingAs(new Fakes\User)
                ->postJson('/horizon/api/queues/redis/default/move', $move)
                ->assertStatus(422);
        }

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/queues/redis/default:notify/move', ['to_queue' => 'low'])
            ->assertStatus(422);
    }
}
