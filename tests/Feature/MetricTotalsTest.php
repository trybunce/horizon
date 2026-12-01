<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Tests\IntegrationTest;

class MetricTotalsTest extends IntegrationTest
{
    public function test_totals_count_every_outcome_of_a_job_and_its_queue()
    {
        $this->runJobs();

        $expected = ['processed' => 2, 'failed' => 1, 'timed_out' => 1, 'released' => 1];

        $this->assertSame($expected, resolve(MetricsRepository::class)->totalsForQueue('default'));
        $this->assertSame(['processed' => 2, 'failed' => 0, 'timed_out' => 1, 'released' => 0], resolve(MetricsRepository::class)->totalsForJob(Jobs\BasicJob::class));
        $this->assertSame(['processed' => 0, 'failed' => 1, 'timed_out' => 0, 'released' => 0], resolve(MetricsRepository::class)->totalsForJob(Jobs\FailingJob::class));
        $this->assertSame(['processed' => 0, 'failed' => 0, 'timed_out' => 0, 'released' => 1], resolve(MetricsRepository::class)->totalsForJob(Jobs\ReleasingJob::class));
    }

    public function test_totals_never_go_down_across_snapshots()
    {
        $metrics = resolve(MetricsRepository::class);

        $this->runJobs();
        $before = $metrics->totalsForQueue('default');

        $metrics->snapshot();

        $this->assertSame($before, $metrics->totalsForQueue('default'));
        $this->assertSame(0, $metrics->throughputForQueue('default'));

        Queue::push(new Jobs\BasicJob);
        $this->work();
        $metrics->snapshot();
        $metrics->snapshot();

        $this->assertSame(['processed' => 3, 'failed' => 1, 'timed_out' => 1, 'released' => 1], $metrics->totalsForQueue('default'));
        $this->assertSame(['processed' => 3, 'failed' => 0, 'timed_out' => 1, 'released' => 0], $metrics->totalsForJob(Jobs\BasicJob::class));
    }

    public function test_totals_are_zero_for_unknown_jobs_and_queues()
    {
        $empty = ['processed' => 0, 'failed' => 0, 'timed_out' => 0, 'released' => 0];

        $this->assertSame($empty, resolve(MetricsRepository::class)->totalsForJob('App\Jobs\Unknown'));
        $this->assertSame($empty, resolve(MetricsRepository::class)->totalsForQueue('unknown'));
    }

    /**
     * Run jobs that complete, fail, time out and get released.
     *
     * @return void
     */
    protected function runJobs()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\FailingJob);
        Queue::push(new Jobs\ReleasingJob);
        $this->work(4);

        Queue::push(new Jobs\BasicJob);
        event(new JobTimedOut('redis', Queue::connection('redis')->pop('default'), 60));
    }
}
