<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Tests\ControllerTest;

class MetricsControllerTest extends ControllerTest
{
    public function test_overview_lists_each_job_and_combines_their_snapshots_per_minute()
    {
        $this->snapshots('job:App\Jobs\Fast', [
            ['throughput' => 30, 'runtime' => 100, 'wait' => 2000, 'failed' => 1, 'timed_out' => 0, 'time' => 1700000000],
            ['throughput' => null, 'runtime' => 100, 'wait' => 1500, 'failed' => 0, 'timed_out' => 0, 'time' => 1700000300],
        ]);

        $this->snapshots('job:App\Jobs\Slow', [
            ['throughput' => 10, 'runtime' => 500, 'wait' => null, 'failed' => 2, 'timed_out' => 1, 'time' => 1700000001],
            ['throughput' => null, 'runtime' => null, 'failed' => 0, 'timed_out' => 0, 'time' => 1700000300],
        ]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/metrics/overview/jobs');

        $response->assertOk();
        $response->assertExactJson([
            'items' => [
                ['name' => 'App\Jobs\Fast', 'throughput' => 30, 'runtime' => 0.1, 'wait' => 1.5, 'failed' => 1, 'timed_out' => 0],
                ['name' => 'App\Jobs\Slow', 'throughput' => 10, 'runtime' => null, 'wait' => null, 'failed' => 2, 'timed_out' => 1],
            ],
            'snapshots' => [
                // (30 * 100 + 10 * 500) / 40 = 200ms...
                ['time' => 1700000000, 'throughput' => 40, 'runtime' => 0.2, 'failed' => 3, 'timed_out' => 1],
                ['time' => 1700000300, 'throughput' => 0, 'runtime' => null, 'failed' => 0, 'timed_out' => 0],
            ],
        ]);
    }

    public function test_overview_of_queues_reads_snapshots_stored_before_failures_were_counted()
    {
        $this->snapshots('queue:default', [
            ['throughput' => 5, 'runtime' => 250, 'wait' => 12, 'time' => 1700000000],
        ]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/metrics/overview/queues');

        $response->assertExactJson([
            'items' => [
                ['name' => 'default', 'throughput' => 5, 'runtime' => 0.25, 'wait' => 12, 'failed' => 0, 'timed_out' => 0],
            ],
            'snapshots' => [
                ['time' => 1700000000, 'throughput' => 5, 'runtime' => 0.25, 'failed' => 0, 'timed_out' => 0],
            ],
        ]);
    }

    public function test_overview_includes_memory_and_cpu_when_insights_are_enabled()
    {
        config(['horizon.insights.enabled' => true]);

        $this->snapshots('job:App\Jobs\Fast', [
            ['throughput' => 30, 'runtime' => 100, 'failed' => 0, 'timed_out' => 0, 'peak_memory' => 3000, 'heap_growth' => 10, 'cpu' => 20, 'time' => 1700000000],
            ['throughput' => 10, 'runtime' => 100, 'failed' => 0, 'timed_out' => 0, 'peak_memory' => null, 'heap_growth' => null, 'cpu' => 40, 'time' => 1700000300],
        ]);

        $this->snapshots('job:App\Jobs\Slow', [
            ['throughput' => 10, 'runtime' => 500, 'failed' => 0, 'timed_out' => 0, 'peak_memory' => 5000, 'heap_growth' => -4, 'cpu' => 100, 'time' => 1700000001],
            ['throughput' => 0, 'runtime' => 500, 'failed' => 0, 'timed_out' => 0, 'time' => 1700000300],
        ]);

        $this->snapshots('job:App\Jobs\Unmeasured', [
            ['throughput' => 5, 'runtime' => 100, 'failed' => 0, 'timed_out' => 0, 'time' => 1700000002],
        ]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/metrics/overview/jobs');

        // The peak is the highest of the stored windows, the growth their sum and the CPU time the latest...
        $this->assertSame([3000, 5000, null], $response->json('items.*.peak_memory'));
        $this->assertSame([10, -4, null], $response->json('items.*.heap_growth'));
        $this->assertSame([0.04, null, null], $response->json('items.*.cpu'));

        // Combined per minute: highest peak, summed growth and CPU time weighted by throughput, (30 * 20 + 10 * 100) / 40 = 40ms...
        $this->assertSame([5000, null], $response->json('snapshots.*.peak_memory'));
        $this->assertSame([6, null], $response->json('snapshots.*.heap_growth'));
        $this->assertSame([0.04, 0.04], $response->json('snapshots.*.cpu'));
    }

    public function test_overview_leaves_out_memory_and_cpu_when_insights_are_disabled()
    {
        $this->snapshots('job:App\Jobs\Fast', [
            ['throughput' => 30, 'runtime' => 100, 'failed' => 0, 'timed_out' => 0, 'peak_memory' => 3000, 'heap_growth' => 10, 'cpu' => 20, 'time' => 1700000000],
        ]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/metrics/overview/jobs');

        $this->assertArrayNotHasKey('peak_memory', $response->json('items.0'));
        $this->assertArrayNotHasKey('cpu', $response->json('snapshots.0'));
    }

    public function test_job_snapshots_report_wait_in_seconds_and_missing_values_as_null()
    {
        $this->snapshots('job:App\Jobs\Fast', [
            ['throughput' => 3, 'runtime' => 1500, 'wait' => 2500, 'failed' => 0, 'timed_out' => 0, 'time' => 1700000000],
            ['throughput' => null, 'runtime' => null, 'wait' => null, 'failed' => 0, 'timed_out' => 0, 'time' => 1700000300],
        ]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/metrics/jobs/'.urlencode('App\Jobs\Fast'));

        $this->assertSame([1.5, null], $response->json('*.runtime'));
        $this->assertSame([2.5, null], $response->json('*.wait'));
        $this->assertSame([3, 0], $response->json('*.throughput'));
    }

    public function test_queue_snapshots_report_missing_runtime_as_null()
    {
        $this->snapshots('queue:default', [
            ['throughput' => null, 'runtime' => null, 'wait' => 4, 'time' => 1700000000],
        ]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/metrics/queues/default');

        $this->assertNull($response->json('0.runtime'));
        $this->assertSame(4, $response->json('0.wait'));
    }

    public function test_overview_of_scheduled_tasks_lists_each_task_and_combines_their_snapshots()
    {
        $this->snapshots('task:php artisan inspire', [
            ['throughput' => 2, 'runtime' => 1500, 'failed' => 1, 'time' => 1700000000],
        ]);

        $this->snapshots('task:prune', [
            ['throughput' => 1, 'runtime' => 3000, 'failed' => 0, 'time' => 1700000002],
        ]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/metrics/tasks');

        $response->assertExactJson([
            'items' => [
                ['name' => 'php artisan inspire', 'throughput' => 2, 'runtime' => 1.5, 'wait' => null, 'failed' => 1, 'timed_out' => 0],
                ['name' => 'prune', 'throughput' => 1, 'runtime' => 3, 'wait' => null, 'failed' => 0, 'timed_out' => 0],
            ],
            'snapshots' => [
                ['time' => 1700000000, 'throughput' => 3, 'runtime' => 2, 'failed' => 1, 'timed_out' => 0],
            ],
        ]);
    }

    public function test_task_snapshots_are_found_by_the_task_name()
    {
        $this->snapshots('task:php artisan inspire --quiet', [
            ['throughput' => 2, 'runtime' => 1500, 'failed' => 1, 'time' => 1700000000],
        ]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/metrics/task?name='.urlencode('php artisan inspire --quiet'));

        $this->assertSame([1.5], $response->json('*.runtime'));
        $this->assertSame([2], $response->json('*.throughput'));
        $this->assertSame([1], $response->json('*.failed'));
    }

    /**
     * Store the given snapshots for a measured job, queue or task.
     *
     * @param  string  $key
     * @param  array  $snapshots
     * @return void
     */
    protected function snapshots($key, array $snapshots)
    {
        $connection = Redis::connection('horizon');

        $connection->sadd(match (strstr($key, ':', true)) {
            'job' => 'measured_jobs',
            'task' => 'measured_tasks',
            default => 'measured_queues',
        }, $key);

        foreach ($snapshots as $snapshot) {
            $connection->zadd('snapshot:'.$key, $snapshot['time'], json_encode($snapshot));
        }
    }
}
