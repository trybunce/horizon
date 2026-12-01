<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Tests\IntegrationTest;

class JobResourceMetricsTest extends IntegrationTest
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_jobs_are_not_measured_when_insights_are_disabled()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob);
        $this->work(2);

        $this->assertSame(
            ['peak_memory' => null, 'heap_growth' => null, 'total_heap_growth' => 0, 'cpu' => null],
            resolve(MetricsRepository::class)->resourcesForJob(Jobs\BasicJob::class)
        );
    }

    public function test_each_worker_skips_its_first_job()
    {
        config(['horizon.insights.enabled' => true]);

        Queue::push(new Jobs\BasicJob);
        $this->work();

        $this->assertNull(resolve(MetricsRepository::class)->resourcesForJob(Jobs\BasicJob::class)['cpu']);

        Queue::push(new Jobs\BasicJob);
        $this->work();

        foreach ([
            resolve(MetricsRepository::class)->resourcesForJob(Jobs\BasicJob::class),
            resolve(MetricsRepository::class)->resourcesForQueue('default'),
        ] as $resources) {
            $this->assertGreaterThanOrEqual(memory_get_usage() / 2, $resources['peak_memory']);
            $this->assertIsInt($resources['heap_growth']);
            $this->assertGreaterThanOrEqual(0, $resources['cpu']);
        }
    }

    public function test_the_first_job_is_measured_when_it_should_not_be_skipped()
    {
        config(['horizon.insights.enabled' => true, 'horizon.insights.skip_first_job' => false]);

        Queue::push(new Jobs\BasicJob);
        $this->work();

        $this->assertNotNull(resolve(MetricsRepository::class)->resourcesForJob(Jobs\BasicJob::class)['peak_memory']);
    }

    public function test_failed_jobs_are_not_measured()
    {
        config(['horizon.insights.enabled' => true, 'horizon.insights.skip_first_job' => false]);

        Queue::push(new Jobs\FailingJob);
        $this->work();

        $this->assertNull(resolve(MetricsRepository::class)->resourcesForQueue('default')['peak_memory']);
    }

    public function test_peak_is_the_window_maximum_growth_the_window_sum_and_cpu_a_moving_average()
    {
        config(['horizon.metrics.ema_alpha' => 0.5]);

        $metrics = resolve(MetricsRepository::class);

        $metrics->incrementJob('App\Jobs\Report', 100, ['peak_memory' => 300, 'heap_growth' => 10, 'cpu' => 4]);
        $metrics->incrementJob('App\Jobs\Report', 100, ['peak_memory' => 200, 'heap_growth' => -2, 'cpu' => 8]);
        $metrics->incrementQueue('default', 100, ['peak_memory' => 50, 'heap_growth' => 7, 'cpu' => 2.5]);

        $this->assertEquals(
            ['peak_memory' => 300, 'heap_growth' => 8, 'total_heap_growth' => 8, 'cpu' => 6],
            $metrics->resourcesForJob('App\Jobs\Report')
        );

        $this->assertEquals(
            ['peak_memory' => 50, 'heap_growth' => 7, 'total_heap_growth' => 7, 'cpu' => 2.5],
            $metrics->resourcesForQueue('default')
        );
    }

    public function test_snapshots_close_the_window_of_peak_and_growth_while_cpu_carries_on()
    {
        config(['horizon.metrics.ema_alpha' => 0.5]);

        $metrics = resolve(MetricsRepository::class);

        $metrics->incrementJob('App\Jobs\Report', 100, ['peak_memory' => 300, 'heap_growth' => 10, 'cpu' => 4]);
        $metrics->incrementJob('App\Jobs\Report', 100, ['peak_memory' => 200, 'heap_growth' => -2, 'cpu' => 8]);
        $metrics->snapshot();

        $this->assertEquals(
            ['peak_memory' => null, 'heap_growth' => null, 'total_heap_growth' => 8, 'cpu' => 6],
            $metrics->resourcesForJob('App\Jobs\Report')
        );

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
        $metrics->incrementJob('App\Jobs\Report', 100, ['peak_memory' => 50, 'heap_growth' => 5, 'cpu' => 2]);
        $metrics->snapshot();

        $this->assertEquals(
            ['peak_memory' => null, 'heap_growth' => null, 'total_heap_growth' => 13, 'cpu' => 4],
            $metrics->resourcesForJob('App\Jobs\Report')
        );

        $snapshots = $metrics->snapshotsForJob('App\Jobs\Report');

        $this->assertEquals([300, 50], array_column($snapshots, 'peak_memory'));
        $this->assertEquals([8, 5], array_column($snapshots, 'heap_growth'));
        $this->assertEquals([6, 4], array_column($snapshots, 'cpu'));
    }

    public function test_snapshots_of_a_window_without_measured_jobs_have_no_peak_or_growth()
    {
        $metrics = resolve(MetricsRepository::class);

        $metrics->incrementJob('App\Jobs\Report', 100, ['peak_memory' => 300, 'heap_growth' => 10, 'cpu' => 4]);
        $metrics->snapshot();

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
        $metrics->incrementJob('App\Jobs\Report', 100);
        $metrics->snapshot();

        $snapshot = $metrics->snapshotsForJob('App\Jobs\Report')[1];

        $this->assertNull($snapshot->peak_memory);
        $this->assertNull($snapshot->heap_growth);
        $this->assertEquals(4, $snapshot->cpu);
    }
}
