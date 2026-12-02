<?php

namespace Laravel\Horizon\Tests\Controller;

use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Mockery;

class WorkloadControllerTest extends ControllerTest
{
    protected function setUp(): void
    {
        parent::setUp();

        $supervisors = Mockery::mock(SupervisorRepository::class);
        $supervisors->shouldReceive('all')->andReturn([
            (object) ['processes' => ['redis:default' => 1, 'redis:low,high' => 2]],
        ]);

        $this->app->instance(SupervisorRepository::class, $supervisors);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_workload_includes_actual_and_expected_wait()
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1700000000));

        $this->workQueues(['redis:default' => 2, 'redis:high,low' => 1]);

        $this->ready('default', '1699999988');
        $this->ready('high', '1699999998');
        $this->ready('low', '1699999980');

        resolve(MetricsRepository::class)->recordWait('App\Jobs\Measured', 'default', 4000);
        resolve(MetricsRepository::class)->recordWait('App\Jobs\Measured', 'high', 1000);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/workload');

        $response->assertOk();
        $response->assertJson([
            [
                'name' => 'default',
                'length' => 1,
                'processes' => 2,
                'actual_wait' => 12,
                'expected_wait' => 4,
                'split_queues' => null,
            ],
            [
                'name' => 'high,low',
                'length' => 2,
                'processes' => 1,
                'actual_wait' => 20,
                'expected_wait' => 1,
                'split_queues' => [
                    'high' => ['name' => 'high', 'length' => 1, 'actual_wait' => 2, 'expected_wait' => 1],
                    'low' => ['name' => 'low', 'length' => 1, 'actual_wait' => 20, 'expected_wait' => null],
                ],
            ],
        ]);

        $this->assertArrayHasKey('wait', $response->json(0));
        $this->assertArrayHasKey('wait', $response->json('1.split_queues.low'));
    }

    public function test_expected_wait_is_null_before_any_job_was_measured()
    {
        $this->workQueues(['redis:default' => 1]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/workload');

        $this->assertSame(0, $response->json('0.actual_wait'));
        $this->assertNull($response->json('0.expected_wait'));
    }

    /**
     * Pretend a supervisor is working the given queues.
     *
     * @param  array  $processes
     * @return void
     */
    protected function workQueues(array $processes)
    {
        $supervisors = Mockery::mock(SupervisorRepository::class);
        $supervisors->shouldReceive('all')->andReturn([(object) ['processes' => $processes]]);
        $this->app->instance(SupervisorRepository::class, $supervisors);
    }

    /**
     * Put a job pushed at the given time on the given ready queue.
     *
     * @param  string  $queue
     * @param  string  $pushedAt
     * @return void
     */
    protected function ready($queue, $pushedAt)
    {
        Redis::connection('default')->rpush('queues:'.$queue, json_encode([
            'uuid' => uniqid(),
            'displayName' => 'App\Jobs\Measured',
            'attempts' => 0,
            'pushedAt' => $pushedAt,
        ]));
    }

    public function test_workload_includes_delayed_and_failed_counts_per_queue()
    {
        Queue::push(new BasicJob);
        Queue::later(60, new BasicJob);
        Queue::later(60, new BasicJob);
        Queue::later(60, new BasicJob, '', 'high');

        $this->storeFailed('default', 1);
        $this->storeFailed('low', 2);
        $this->storeFailed('high', 3);
        $this->storeFailed('high', 4);
        $this->storeFailed('high', 5, 'other-connection');

        $workload = collect($this->actingAs(new Fakes\User)->getJson('/horizon/api/workload')->json())->keyBy('name');

        $this->assertSame(1, $workload['default']['length']);
        $this->assertSame(2, $workload['default']['delayed']);
        $this->assertSame(1, $workload['default']['failed']);

        $this->assertSame(1, $workload['low,high']['delayed']);
        $this->assertSame(3, $workload['low,high']['failed']);
        $this->assertSame(
            [['low', 0, 1], ['high', 1, 2]],
            array_map(fn ($queue) => [$queue['name'], $queue['delayed'], $queue['failed']], array_values($workload['low,high']['split_queues']))
        );
    }

    public function test_deleted_failed_jobs_are_no_longer_counted()
    {
        $this->storeFailed('default', 1);
        $this->storeFailed('default', 2);

        resolve(JobRepository::class)->deleteFailed(1);

        $workload = collect($this->actingAs(new Fakes\User)->getJson('/horizon/api/workload')->json())->keyBy('name');

        $this->assertSame(1, $workload['default']['failed']);
    }

    public function test_failed_jobs_older_than_the_failed_trim_window_are_not_counted()
    {
        $this->storeFailed('default', 1);

        $this->travel(config('horizon.trim.failed') + 1)->minutes();

        $workload = collect($this->actingAs(new Fakes\User)->getJson('/horizon/api/workload')->json())->keyBy('name');

        $this->assertSame(0, $workload['default']['failed']);
    }

    public function test_failed_count_is_null_when_the_job_repository_can_not_count_by_queue()
    {
        $this->app->instance(JobRepository::class, Mockery::mock(JobRepository::class));

        $workload = collect($this->actingAs(new Fakes\User)->getJson('/horizon/api/workload')->json())->keyBy('name');

        $this->assertNull($workload['default']['failed']);
        $this->assertNull($workload['low,high']['failed']);
        $this->assertNull($workload['low,high']['split_queues']['low']['failed']);
    }

    /**
     * Store a failed job for the given queue.
     *
     * @param  string  $queue
     * @param  int  $id
     * @param  string  $connection
     * @return void
     */
    protected function storeFailed($queue, $id, $connection = 'redis')
    {
        resolve(JobRepository::class)->failed(
            new Exception('Failed'), $connection, $queue, new JobPayload(json_encode(['id' => $id, 'displayName' => 'foo']))
        );
    }
}
