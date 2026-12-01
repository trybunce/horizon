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

    /**
     * Store the given snapshots for a measured job or queue.
     *
     * @param  string  $key
     * @param  array  $snapshots
     * @return void
     */
    protected function snapshots($key, array $snapshots)
    {
        $connection = Redis::connection('horizon');

        $connection->sadd(str_starts_with($key, 'job:') ? 'measured_jobs' : 'measured_queues', $key);

        foreach ($snapshots as $snapshot) {
            $connection->zadd('snapshot:'.$key, $snapshot['time'], json_encode($snapshot));
        }
    }
}
