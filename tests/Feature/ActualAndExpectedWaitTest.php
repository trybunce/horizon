<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Tests\IntegrationTest;
use Laravel\Horizon\WaitTimeCalculator;
use Mockery;

class ActualAndExpectedWaitTest extends IntegrationTest
{
    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1700000000));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_actual_wait_is_the_age_of_the_oldest_ready_job()
    {
        $this->ready('default', ['pushedAt' => '1699999969.5']);
        $this->ready('default', ['pushedAt' => '1699999990']);

        $this->assertSame(30.5, resolve(WaitTimeCalculator::class)->actualWaitFor('redis', 'default'));
    }

    public function test_actual_wait_of_a_delayed_job_counts_from_the_time_it_became_available()
    {
        $this->ready('default', ['pushedAt' => '1699999900', 'delay' => 60]);

        $this->assertSame(40.0, resolve(WaitTimeCalculator::class)->actualWaitFor('redis', 'default'));
    }

    public function test_actual_wait_is_zero_for_an_empty_queue_and_unknown_for_foreign_payloads()
    {
        $this->ready('foreign', ['uuid' => 'not-pushed-by-horizon']);

        $this->assertSame(0.0, resolve(WaitTimeCalculator::class)->actualWaitFor('redis', 'default'));
        $this->assertNull(resolve(WaitTimeCalculator::class)->actualWaitFor('redis', 'foreign'));
    }

    public function test_expected_wait_is_the_moving_average_wait_in_seconds()
    {
        resolve(MetricsRepository::class)->recordWait('App\Jobs\Measured', 'default', 1500);

        $this->assertSame(1.5, resolve(WaitTimeCalculator::class)->expectedWaitFor('default'));
        $this->assertNull(resolve(WaitTimeCalculator::class)->expectedWaitFor('unmeasured'));
    }

    public function test_waits_are_listed_for_each_queue_including_queues_worked_together()
    {
        $supervisors = Mockery::mock(SupervisorRepository::class);
        $supervisors->shouldReceive('all')->andReturn([
            (object) ['processes' => ['redis:default' => 1, 'redis:high,low' => 2]],
            (object) ['processes' => ['redis:default' => 1]],
        ]);
        $this->app->instance(SupervisorRepository::class, $supervisors);

        $this->ready('low', ['pushedAt' => '1699999995']);
        resolve(MetricsRepository::class)->recordWait('App\Jobs\Measured', 'high', 2000);

        $this->assertEquals([
            'redis:default' => ['actual' => 0.0, 'expected' => null],
            'redis:high' => ['actual' => 0.0, 'expected' => 2.0],
            'redis:low' => ['actual' => 5.0, 'expected' => null],
        ], resolve(WaitTimeCalculator::class)->waits());
    }

    /**
     * Put a job payload on the given ready queue.
     *
     * @param  string  $queue
     * @param  array  $payload
     * @return void
     */
    protected function ready($queue, array $payload)
    {
        Redis::connection('default')->rpush('queues:'.$queue, json_encode([
            'uuid' => uniqid(),
            'displayName' => 'App\Jobs\Measured',
            'attempts' => 0,
            ...$payload,
        ]));
    }
}
