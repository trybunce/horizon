<?php

namespace Laravel\Horizon\Tests\Feature\Mcp;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\TrendRepository;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Mcp\HorizonServer;
use Laravel\Horizon\Mcp\Tools\GetMetrics;
use Laravel\Horizon\Mcp\Tools\GetTrends;
use Laravel\Horizon\Mcp\Tools\ListSupervisors;
use Laravel\Horizon\Mcp\Tools\QueueOverview;
use Laravel\Horizon\Supervisor;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\InteractsWithQueuePausing;
use Mockery;

class MonitoringToolsTest extends McpTestCase
{
    use InteractsWithQueuePausing;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_queue_overview_reports_the_status_counts_and_each_queue()
    {
        $this->useRedisCacheForQueuePausing();

        $master = new MasterSupervisor;
        $master->name = 'risa';
        resolve(MasterSupervisorRepository::class)->update($master);

        $this->fakeSupervisors(['redis:default' => 2, 'redis:emails' => 1]);

        Queue::push(new BasicJob);
        Queue::push(new BasicJob);

        app('queue')->pause('redis', 'emails');

        $data = HorizonServer::tool(QueueOverview::class)->data();

        $this->assertSame('running', $data['status']);
        $this->assertSame(2, $data['recent_jobs']);
        $this->assertSame(0, $data['failed_jobs']);
        $this->assertSame(3, $data['processes']);
        $this->assertArrayHasKey('jobs_per_minute', $data);

        $queues = collect($data['queues'])->keyBy('name');

        $this->assertSame(['emails', 'default'], $queues->keys()->sortDesc()->values()->all());
        $this->assertSame(2, $queues['default']['backlog']);
        $this->assertSame(2, $queues['default']['processes']);
        $this->assertFalse($queues['default']['paused']);
        $this->assertArrayHasKey('time_to_clear', $queues['default']);
        $this->assertArrayHasKey('actual_wait', $queues['default']);
        $this->assertArrayHasKey('expected_wait', $queues['default']);
        $this->assertTrue($queues['emails']['paused']);
    }

    public function test_list_supervisors_reports_masters_and_their_pools()
    {
        $this->useRedisCacheForQueuePausing();

        $master = new MasterSupervisor;
        $master->name = 'risa';
        resolve(MasterSupervisorRepository::class)->update($master);

        $options = new SupervisorOptions('risa:pool', 'redis', 'default,emails', balance: 'auto', maxProcesses: 4, memory: 256);
        resolve(SupervisorRepository::class)->update(new Supervisor($options));

        app('queue')->pause('redis', 'emails');

        $data = HorizonServer::tool(ListSupervisors::class)->data();

        $this->assertSame('risa', $data['masters'][0]['name']);
        $this->assertSame('running', $data['masters'][0]['status']);
        $this->assertGreaterThan(0, $data['masters'][0]['memory_mb']);
        $this->assertSame(64.0, (float) $data['masters'][0]['memory_limit_mb']);

        $pool = $data['masters'][0]['supervisors'][0];

        $this->assertSame('risa:pool', $pool['name']);
        $this->assertSame(['redis:default' => 0, 'redis:emails' => 0], $pool['processes']);
        $this->assertSame('auto', $pool['options']['balance']);
        $this->assertSame(4, $pool['options']['maxProcesses']);
        $this->assertSame(256.0, (float) $pool['memory_limit_mb']);
        $this->assertSame(['emails'], $pool['paused_queues']);
    }

    public function test_list_supervisors_reports_queue_weights()
    {
        $master = new MasterSupervisor;
        $master->name = 'risa';
        resolve(MasterSupervisorRepository::class)->update($master);

        $options = new SupervisorOptions('risa:pool', 'redis', 'high,default', balance: 'off', queueWeights: ['high' => 3]);
        resolve(SupervisorRepository::class)->update(new Supervisor($options));

        $pool = HorizonServer::tool(ListSupervisors::class)->data()['masters'][0]['supervisors'][0];

        $this->assertSame(['high' => 3], $pool['options']['queueWeights']);
    }

    public function test_get_metrics_lists_measured_entries_with_totals_and_one_entry_history()
    {
        $metrics = resolve(MetricsRepository::class);

        $metrics->incrementJob('App\Jobs\SendInvoice', 2000);
        $metrics->incrementCounter('App\Jobs\SendInvoice', 'default', 'failed');
        $metrics->incrementQueue('default', 2000);
        $metrics->incrementTask('backup:run', 5000);
        $metrics->snapshot();
        $metrics->incrementJob('App\Jobs\SendInvoice', 1000);

        $jobs = HorizonServer::tool(GetMetrics::class)->data();

        $this->assertSame('jobs', $jobs['type']);
        $this->assertSame('App\Jobs\SendInvoice', $jobs['items'][0]['name']);
        $this->assertSame(1, $jobs['items'][0]['throughput']);
        $this->assertEquals(2, $jobs['items'][0]['runtime']);
        $this->assertSame(1, $jobs['items'][0]['failed']);
        $this->assertSame(['processed' => 2, 'failed' => 1, 'timed_out' => 0, 'released' => 0], $jobs['items'][0]['totals']);

        $this->assertSame('default', HorizonServer::tool(GetMetrics::class, ['type' => 'queues'])->data()['items'][0]['name']);
        $this->assertSame('backup:run', HorizonServer::tool(GetMetrics::class, ['type' => 'tasks'])->data()['items'][0]['name']);

        $history = HorizonServer::tool(GetMetrics::class, ['type' => 'jobs', 'name' => 'App\Jobs\SendInvoice'])->data();

        $this->assertCount(1, $history['snapshots']);
        $this->assertSame(1, $history['snapshots'][0]['throughput']);
        $this->assertEquals(2, $history['snapshots'][0]['runtime']);
        $this->assertSame(2, $history['totals']['processed']);
    }

    public function test_get_trends_summarizes_each_queue_and_restarts_with_insights()
    {
        $bucket = 1699999200;

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($bucket + 450));

        $this->fakeSupervisors(['redis:default' => 1]);

        Queue::push(new BasicJob);
        Queue::push(new BasicJob);

        $trends = resolve(TrendRepository::class);
        $trends->sample();
        $trends->recordFailure('default');

        $data = HorizonServer::tool(GetTrends::class)->data();

        $this->assertSame(15, $data['window']['interval_minutes']);
        $this->assertSame('default', $data['queues'][0]['queue']);
        $this->assertSame(['latest' => 2, 'peak' => 2], $data['queues'][0]['backlog']);
        $this->assertSame(1, $data['queues'][0]['failures']['total']);
        $this->assertArrayNotHasKey('series', $data['queues'][0]);
        $this->assertArrayNotHasKey('restarts', $data);

        config(['horizon.insights.enabled' => true]);

        resolve(InsightsRepository::class)->recordRestart('risa:pool', 'default', 'memory');

        $data = HorizonServer::tool(GetTrends::class, ['queue' => 'default'])->data();

        $this->assertSame(['memory' => 1], $data['restarts']);
        $this->assertCount(1, $data['queues']);
        $this->assertSame([['time' => CarbonImmutable::createFromTimestamp($bucket)->toIso8601String(), 'backlog' => 2, 'wait' => 0, 'failures' => 1]], $data['queues'][0]['series']);
    }

    /**
     * Fake the supervisors with the given processes per queue.
     *
     * @param  array  $processes
     * @return void
     */
    protected function fakeSupervisors(array $processes)
    {
        $supervisors = Mockery::mock(SupervisorRepository::class);
        $supervisors->shouldReceive('all')->andReturn([(object) ['processes' => $processes]]);

        $this->app->instance(SupervisorRepository::class, $supervisors);
    }
}
