<?php

namespace Laravel\Horizon\Tests\Controller;

use Exception;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\JobRepository;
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
