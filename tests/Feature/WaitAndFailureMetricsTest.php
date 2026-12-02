<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Events\JobReserved;
use Laravel\Horizon\Stopwatch;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;

class WaitAndFailureMetricsTest extends IntegrationTest
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_runtime_is_an_exponential_moving_average()
    {
        $stopwatch = Mockery::mock(Stopwatch::class);
        $stopwatch->shouldReceive('start', 'forget');
        $stopwatch->shouldReceive('check')->andReturn(100, 200);
        $this->app->instance(Stopwatch::class, $stopwatch);

        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob);
        $this->work(2);

        // The first sample seeds the average, then: 0.05 * 200 + 0.95 * 100...
        $this->assertEqualsWithDelta(105, resolve(MetricsRepository::class)->runtimeForJob(Jobs\BasicJob::class), 0.0001);
        $this->assertEqualsWithDelta(105, resolve(MetricsRepository::class)->runtimeForQueue('default'), 0.0001);
    }

    public function test_moving_average_alpha_is_clamped_between_zero_and_one()
    {
        $metrics = resolve(MetricsRepository::class);

        config(['horizon.metrics.ema_alpha' => 5]);
        $metrics->incrementQueue('high', 100);
        $metrics->incrementQueue('high', 200);

        config(['horizon.metrics.ema_alpha' => -1]);
        $metrics->incrementQueue('low', 100);
        $metrics->incrementQueue('low', 200);

        $this->assertEqualsWithDelta(200, $metrics->runtimeForQueue('high'), 0.0001);
        $this->assertEqualsWithDelta(100, $metrics->runtimeForQueue('low'), 0.0001);
    }

    public function test_wait_is_measured_from_the_time_the_job_was_pushed()
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1700000000));

        $this->reserve(['pushedAt' => '1699999998.5', 'attempts' => 1]);
        $this->reserve(['pushedAt' => '1699999996', 'attempts' => 1]);

        // 1500ms, then 0.05 * 4000 + 0.95 * 1500...
        $this->assertEqualsWithDelta(1625, resolve(MetricsRepository::class)->waitForJob('App\Jobs\Measured'), 0.001);
        $this->assertEqualsWithDelta(1625, resolve(MetricsRepository::class)->waitForQueue('default'), 0.001);
    }

    public function test_wait_of_a_delayed_job_is_measured_from_the_time_it_became_available()
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1700000000));

        $this->reserve(['pushedAt' => '1699999900', 'delay' => 90, 'attempts' => 1]);

        $this->assertEqualsWithDelta(10000, resolve(MetricsRepository::class)->waitForJob('App\Jobs\Measured'), 0.001);
    }

    public function test_wait_is_never_negative()
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1700000000));

        $this->reserve(['pushedAt' => '1700000005', 'attempts' => 1]);

        $this->assertSame(0.0, resolve(MetricsRepository::class)->waitForJob('App\Jobs\Measured'));
    }

    public function test_wait_is_not_measured_for_later_attempts_or_payloads_without_a_push_time()
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1700000000));

        $this->reserve(['pushedAt' => '1699999000', 'attempts' => 2]);
        $this->reserve(['attempts' => 1]);

        $this->assertNull(resolve(MetricsRepository::class)->waitForJob('App\Jobs\Measured'));
        $this->assertNull(resolve(MetricsRepository::class)->waitForQueue('default'));
    }

    public function test_wait_is_measured_when_a_job_is_worked()
    {
        Queue::push(new Jobs\BasicJob);
        $this->work();

        $this->assertGreaterThanOrEqual(0, resolve(MetricsRepository::class)->waitForJob(Jobs\BasicJob::class));
        $this->assertGreaterThanOrEqual(0, resolve(MetricsRepository::class)->waitForQueue('default'));
    }

    public function test_snapshots_include_wait_and_failure_counts()
    {
        config(['horizon.metrics.ema_alpha' => 0.5]);

        $stopwatch = Mockery::mock(Stopwatch::class);
        $stopwatch->shouldReceive('start', 'forget');
        $stopwatch->shouldReceive('check')->andReturn(100);
        $this->app->instance(Stopwatch::class, $stopwatch);

        Queue::push(new Jobs\FailingJob);
        Queue::push(new Jobs\FailingJob);
        $this->work(2);

        Queue::push(new Jobs\FailingJob);
        event(new JobTimedOut('redis', Queue::connection('redis')->pop('default'), 60));

        $metrics = resolve(MetricsRepository::class);
        $metrics->incrementJob(Jobs\FailingJob::class, 100);
        $metrics->incrementQueue('default', 100);

        CarbonImmutable::setTestNow(CarbonImmutable::now());
        $metrics->snapshot();

        $job = $metrics->snapshotsForJob(Jobs\FailingJob::class)[0];
        $queue = $metrics->snapshotsForQueue('default')[0];

        $this->assertEquals(1, $job->throughput);
        $this->assertEquals(100, $job->runtime);
        $this->assertSame(2, $job->failed);
        $this->assertSame(1, $job->timed_out);
        $this->assertGreaterThanOrEqual(0, $job->wait);
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), $job->time);

        $this->assertEquals(1, $queue->throughput);
        $this->assertSame(2, $queue->failed);
        $this->assertSame(1, $queue->timed_out);
        $this->assertSame(0, $queue->wait);

        // Counters start over in the next window while the moving averages carry on...
        $metrics->snapshot();

        $job = $metrics->snapshotsForJob(Jobs\FailingJob::class)[1];

        $this->assertNull($job->throughput);
        $this->assertSame(0, $job->failed);
        $this->assertSame(0, $job->timed_out);
        $this->assertEquals(100, $job->runtime);
        $this->assertNotNull($job->wait);
    }

    /**
     * Dispatch a reserved event for a job with the given payload values.
     *
     * @param  array  $payload
     * @return void
     */
    protected function reserve(array $payload)
    {
        event((new JobReserved(json_encode([
            'uuid' => uniqid(),
            'displayName' => 'App\Jobs\Measured',
            ...$payload,
        ])))->connection('redis')->queue('default'));
    }
}
