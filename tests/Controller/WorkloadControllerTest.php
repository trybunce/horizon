<?php

namespace Laravel\Horizon\Tests\Controller;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Tests\ControllerTest;
use Mockery;

class WorkloadControllerTest extends ControllerTest
{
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
}
