<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Contracts\ExportsMeasurements;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\FailureFingerprint;
use Laravel\Horizon\HorizonServiceProvider;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Supervisor;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\Tests\IntegrationTest;
use Laravel\Horizon\Tests\InteractsWithQueuePausing;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Predis\ClientInterface;
use RuntimeException;

class PrometheusExporterTest extends IntegrationTest
{
    use InteractsWithQueuePausing;

    /**
     * The time the tests are frozen at.
     */
    const NOW = 1800000000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::createFromTimestamp(static::NOW));

        config([
            'horizon.name' => 'Horizon',
            'horizon.metrics.ema_alpha' => 0.5,
            'horizon.insights.enabled' => true,
        ]);
    }

    public function test_exports_the_seeded_state()
    {
        config(['horizon.name' => 'Horizon "EU"']);

        $this->seedMetrics();
        $this->seedSupervisors();
        $this->seedQueues();
        $this->seedJobLists();
        $this->seedRestarts();

        $expected = <<<'PROMETHEUS'
# HELP horizon_job_processed_total Jobs of the class that were processed.
# TYPE horizon_job_processed_total counter
horizon_job_processed_total{job_class="App\\Jobs\\ProcessPodcast"} 1
horizon_job_processed_total{job_class="App\\Jobs\\SendMail"} 2
# HELP horizon_job_failed_total Jobs of the class that failed.
# TYPE horizon_job_failed_total counter
horizon_job_failed_total{job_class="App\\Jobs\\ProcessPodcast"} 0
horizon_job_failed_total{job_class="App\\Jobs\\SendMail"} 1
# HELP horizon_job_retried_total Jobs of the class that were released to be retried.
# TYPE horizon_job_retried_total counter
horizon_job_retried_total{job_class="App\\Jobs\\ProcessPodcast"} 0
horizon_job_retried_total{job_class="App\\Jobs\\SendMail"} 2
# HELP horizon_job_timed_out_total Jobs of the class that timed out.
# TYPE horizon_job_timed_out_total counter
horizon_job_timed_out_total{job_class="App\\Jobs\\ProcessPodcast"} 0
horizon_job_timed_out_total{job_class="App\\Jobs\\SendMail"} 1
# HELP horizon_job_runtime_seconds Moving average runtime of the jobs of the class.
# TYPE horizon_job_runtime_seconds gauge
horizon_job_runtime_seconds{job_class="App\\Jobs\\ProcessPodcast"} 2.5
horizon_job_runtime_seconds{job_class="App\\Jobs\\SendMail"} 1
# HELP horizon_job_wait_seconds Moving average time the jobs of the class waited to be picked up.
# TYPE horizon_job_wait_seconds gauge
horizon_job_wait_seconds{job_class="App\\Jobs\\SendMail"} 1.5
# HELP horizon_job_memory_peak_bytes Peak memory of the workers running jobs of the class since the last snapshot.
# TYPE horizon_job_memory_peak_bytes gauge
horizon_job_memory_peak_bytes{job_class="App\\Jobs\\SendMail"} 10000000
# HELP horizon_job_memory_growth_bytes Net memory growth of the workers over all jobs of the class. May go down.
# TYPE horizon_job_memory_growth_bytes gauge
horizon_job_memory_growth_bytes{job_class="App\\Jobs\\SendMail"} 3072
# HELP horizon_job_cpu_seconds Moving average CPU time of the jobs of the class.
# TYPE horizon_job_cpu_seconds gauge
horizon_job_cpu_seconds{job_class="App\\Jobs\\SendMail"} 0.2
# HELP horizon_queue_processed_total Jobs on the queue that were processed.
# TYPE horizon_queue_processed_total counter
horizon_queue_processed_total{queue="default"} 2
horizon_queue_processed_total{queue="high"} 1
# HELP horizon_queue_failed_total Jobs on the queue that failed.
# TYPE horizon_queue_failed_total counter
horizon_queue_failed_total{queue="default"} 1
horizon_queue_failed_total{queue="high"} 0
# HELP horizon_queue_retried_total Jobs on the queue that were released to be retried.
# TYPE horizon_queue_retried_total counter
horizon_queue_retried_total{queue="default"} 2
horizon_queue_retried_total{queue="high"} 0
# HELP horizon_queue_timed_out_total Jobs on the queue that timed out.
# TYPE horizon_queue_timed_out_total counter
horizon_queue_timed_out_total{queue="default"} 1
horizon_queue_timed_out_total{queue="high"} 0
# HELP horizon_queue_runtime_seconds Moving average runtime of the jobs on the queue.
# TYPE horizon_queue_runtime_seconds gauge
horizon_queue_runtime_seconds{queue="default"} 1
horizon_queue_runtime_seconds{queue="high"} 2.5
# HELP horizon_queue_wait_seconds Moving average time the jobs on the queue waited to be picked up.
# TYPE horizon_queue_wait_seconds gauge
horizon_queue_wait_seconds{queue="default"} 1.5
# HELP horizon_queue_memory_peak_bytes Peak memory of the workers running jobs on the queue since the last snapshot.
# TYPE horizon_queue_memory_peak_bytes gauge
horizon_queue_memory_peak_bytes{queue="default"} 10000000
# HELP horizon_queue_memory_growth_bytes Net memory growth of the workers over all jobs on the queue. May go down.
# TYPE horizon_queue_memory_growth_bytes gauge
horizon_queue_memory_growth_bytes{queue="default"} 3072
# HELP horizon_queue_cpu_seconds Moving average CPU time of the jobs on the queue.
# TYPE horizon_queue_cpu_seconds gauge
horizon_queue_cpu_seconds{queue="default"} 0.2
# HELP horizon_queue_length Jobs ready to be processed on the queue.
# TYPE horizon_queue_length gauge
horizon_queue_length{queue="default",connection="redis",group="default"} 2
horizon_queue_length{queue="high",connection="redis",group="high,low"} 1
horizon_queue_length{queue="low",connection="redis",group="high,low"} 0
# HELP horizon_queue_oldest_pending_seconds Seconds the oldest ready job on the queue has waited.
# TYPE horizon_queue_oldest_pending_seconds gauge
horizon_queue_oldest_pending_seconds{queue="default",connection="redis",group="default"} 12.5
horizon_queue_oldest_pending_seconds{queue="high",connection="redis",group="high,low"} 4
horizon_queue_oldest_pending_seconds{queue="low",connection="redis",group="high,low"} 0
# HELP horizon_queue_processes Worker processes of the group the queue is worked in, shared by its queues.
# TYPE horizon_queue_processes gauge
horizon_queue_processes{queue="default",connection="redis",group="default"} 3
horizon_queue_processes{queue="high",connection="redis",group="high,low"} 2
horizon_queue_processes{queue="low",connection="redis",group="high,low"} 2
# HELP horizon_queue_paused Whether the queue is paused.
# TYPE horizon_queue_paused gauge
horizon_queue_paused{queue="default",connection="redis",group="default"} 0
horizon_queue_paused{queue="high",connection="redis",group="high,low"} 0
horizon_queue_paused{queue="low",connection="redis",group="high,low"} 0
# HELP horizon_queue_time_to_clear_seconds Estimated seconds to clear the queue and the queues before it in its group.
# TYPE horizon_queue_time_to_clear_seconds gauge
horizon_queue_time_to_clear_seconds{queue="default",connection="redis",group="default"} 1
horizon_queue_time_to_clear_seconds{queue="high",connection="redis",group="high,low"} 1
horizon_queue_time_to_clear_seconds{queue="low",connection="redis",group="high,low"} 1
# HELP horizon_jobs Jobs by status: pending, completed, failed and silenced as listed by Horizon, reserved and delayed on the queues being worked.
# TYPE horizon_jobs gauge
horizon_jobs{status="pending"} 3
horizon_jobs{status="reserved"} 1
horizon_jobs{status="delayed"} 2
horizon_jobs{status="completed"} 5
horizon_jobs{status="failed"} 1
horizon_jobs{status="silenced"} 2
# HELP horizon_recent_jobs Jobs listed as recent by Horizon.
# TYPE horizon_recent_jobs gauge
horizon_recent_jobs 8
# HELP horizon_recent_failed_jobs Jobs listed as recently failed by Horizon.
# TYPE horizon_recent_failed_jobs gauge
horizon_recent_failed_jobs 1
# HELP horizon_failure_groups Groups of failed jobs that failed the same way, by state: open or resolved.
# TYPE horizon_failure_groups gauge
horizon_failure_groups{state="open"} 0
horizon_failure_groups{state="resolved"} 0
# HELP horizon_supervisor_processes Worker processes of the supervisor for each group of queues.
# TYPE horizon_supervisor_processes gauge
horizon_supervisor_processes{supervisor="host-abcd:supervisor-1",connection="redis",group="default"} 3
horizon_supervisor_processes{supervisor="host-abcd:supervisor-2",connection="redis",group="high,low"} 2
# HELP horizon_processes Worker processes of all supervisors.
# TYPE horizon_processes gauge
horizon_processes 5
# HELP horizon_supervisor_start_time_seconds Start time of the supervisor since the Unix epoch.
# TYPE horizon_supervisor_start_time_seconds gauge
horizon_supervisor_start_time_seconds{supervisor="host-abcd:supervisor-1"} 1799996400
horizon_supervisor_start_time_seconds{supervisor="host-abcd:supervisor-2"} 1799998200
# HELP horizon_supervisor_memory_bytes Memory used by the supervisor.
# TYPE horizon_supervisor_memory_bytes gauge
horizon_supervisor_memory_bytes{supervisor="host-abcd:supervisor-1"} 31457280
horizon_supervisor_memory_bytes{supervisor="host-abcd:supervisor-2"} 20971520
# HELP horizon_supervisor_memory_limit_bytes Memory limit of the supervisor.
# TYPE horizon_supervisor_memory_limit_bytes gauge
horizon_supervisor_memory_limit_bytes{supervisor="host-abcd:supervisor-1"} 134217728
horizon_supervisor_memory_limit_bytes{supervisor="host-abcd:supervisor-2"} 134217728
# HELP horizon_worker_restarts_total Workers the supervisor restarted, by reason.
# TYPE horizon_worker_restarts_total counter
horizon_worker_restarts_total{supervisor="host-abcd:supervisor-1",connection="redis",group="default",reason="max_jobs"} 1
horizon_worker_restarts_total{supervisor="host-abcd:supervisor-1",connection="redis",group="default",reason="memory"} 2
horizon_worker_restarts_total{supervisor="host-abcd:supervisor-2",connection="redis",group="high,low",reason="crashed"} 1
# HELP horizon_master_supervisor_start_time_seconds Start time of the master supervisor since the Unix epoch.
# TYPE horizon_master_supervisor_start_time_seconds gauge
horizon_master_supervisor_start_time_seconds{master="host-abcd"} 1799992800
horizon_master_supervisor_start_time_seconds{master="host-efgh"} 1799999940
# HELP horizon_master_supervisor_memory_bytes Memory used by the master supervisor.
# TYPE horizon_master_supervisor_memory_bytes gauge
horizon_master_supervisor_memory_bytes{master="host-abcd"} 41943040
horizon_master_supervisor_memory_bytes{master="host-efgh"} 10485760
# HELP horizon_master_supervisor_memory_limit_bytes Memory limit of the master supervisor.
# TYPE horizon_master_supervisor_memory_limit_bytes gauge
horizon_master_supervisor_memory_limit_bytes{master="host-abcd"} 67108864
horizon_master_supervisor_memory_limit_bytes{master="host-efgh"} 67108864
# HELP horizon_master_supervisor_paused Whether the master supervisor is paused.
# TYPE horizon_master_supervisor_paused gauge
horizon_master_supervisor_paused{master="host-abcd"} 0
horizon_master_supervisor_paused{master="host-efgh"} 1
# HELP horizon_up Whether a master supervisor reports in.
# TYPE horizon_up gauge
horizon_up 1
# HELP horizon_info Information about this Horizon installation, always 1.
# TYPE horizon_info gauge
horizon_info{name="Horizon \"EU\""} 1
# HELP horizon_scrape_duration_seconds Seconds it took to gather these metrics.
# TYPE horizon_scrape_duration_seconds gauge
horizon_scrape_duration_seconds DURATION

PROMETHEUS;

        // Queues can only count their reserved and delayed jobs since Laravel 12.19...
        if (! method_exists(RedisQueue::class, 'reservedSize')) {
            $expected = str_replace("horizon_jobs{status=\"reserved\"} 1\nhorizon_jobs{status=\"delayed\"} 2\n", '', $expected);
        }

        $this->assertSame($expected, preg_replace('/^(horizon_scrape_duration_seconds) [0-9.e+-]+$/m', '$1 DURATION', $this->export()));
    }

    public function test_label_values_are_escaped()
    {
        config(['horizon.name' => "Horizon \"EU\"\nWest\\1"]);

        resolve(MetricsRepository::class)->incrementQueue('we"ird\\queue', 100);

        $output = $this->export();

        $this->assertStringContainsString('horizon_info{name="Horizon \\"EU\\"\\nWest\\\\1"} 1'."\n", $output);
        $this->assertStringContainsString('horizon_queue_processed_total{queue="we\\"ird\\\\queue"} 1'."\n", $output);
    }

    public function test_the_prefix_can_be_changed()
    {
        config(['horizon.prometheus.prefix' => 'acme_horizon']);

        $output = $this->export();

        $this->assertStringContainsString("# TYPE acme_horizon_up gauge\nacme_horizon_up 0\n", $output);
        $this->assertStringNotContainsString("\nhorizon_", $output);
    }

    public function test_counters_never_go_down_across_a_snapshot()
    {
        $metrics = resolve(MetricsRepository::class);

        $metrics->incrementJob('App\Jobs\SendMail', 100);
        $metrics->incrementJob('App\Jobs\SendMail', 100);
        $metrics->incrementQueue('default', 100);
        $metrics->incrementQueue('default', 100);
        $metrics->incrementCounter('App\Jobs\SendMail', 'default', 'failed');
        $metrics->incrementCounter('App\Jobs\SendMail', 'default', 'released');
        $metrics->incrementCounter('App\Jobs\SendMail', 'default', 'timed_out');

        $expected = [
            'horizon_job_processed_total{job_class="App\\\\Jobs\\\\SendMail"}' => '2',
            'horizon_job_failed_total{job_class="App\\\\Jobs\\\\SendMail"}' => '1',
            'horizon_job_retried_total{job_class="App\\\\Jobs\\\\SendMail"}' => '1',
            'horizon_job_timed_out_total{job_class="App\\\\Jobs\\\\SendMail"}' => '1',
            'horizon_queue_processed_total{queue="default"}' => '2',
            'horizon_queue_failed_total{queue="default"}' => '1',
            'horizon_queue_retried_total{queue="default"}' => '1',
            'horizon_queue_timed_out_total{queue="default"}' => '1',
        ];

        $this->assertSame($expected, array_intersect_key($this->samples(), $expected));

        $this->artisan('horizon:snapshot');

        $this->assertSame(0, $metrics->throughputForJob('App\Jobs\SendMail'));
        $this->assertSame($expected, array_intersect_key($this->samples(), $expected));

        $metrics->incrementJob('App\Jobs\SendMail', 100);
        $metrics->incrementQueue('default', 100);

        $samples = $this->samples();

        $this->assertSame('3', $samples['horizon_job_processed_total{job_class="App\\\\Jobs\\\\SendMail"}']);
        $this->assertSame('3', $samples['horizon_queue_processed_total{queue="default"}']);
    }

    public function test_insights_series_are_only_exported_when_insights_are_enabled()
    {
        $this->seedMetrics();
        $this->seedSupervisors();
        $this->seedRestarts();

        $insights = [
            'horizon_job_memory_peak_bytes', 'horizon_job_memory_growth_bytes', 'horizon_job_cpu_seconds',
            'horizon_queue_memory_peak_bytes', 'horizon_queue_memory_growth_bytes', 'horizon_queue_cpu_seconds',
            'horizon_worker_restarts_total',
        ];

        $names = fn () => collect($this->samples())->keys()->map(fn ($sample) => strtok($sample, '{'))->unique();

        $this->assertEmpty(array_diff($insights, $names()->all()));

        config(['horizon.insights.enabled' => false]);

        $this->assertEmpty(array_intersect($insights, $names()->all()));
        $this->assertContains('horizon_job_runtime_seconds', $names()->all());
    }

    public function test_each_queue_of_a_group_reports_its_own_pause()
    {
        $this->useRedisCacheForQueuePausing();

        $this->seedSupervisor('host-abcd:supervisor-1', ['redis:emails,reports' => 2], 'emails,reports');

        app('queue')->pause('redis', 'emails');

        $samples = $this->samples();

        $this->assertSame('1', $samples['horizon_queue_paused{queue="emails",connection="redis",group="emails,reports"}']);
        $this->assertSame('0', $samples['horizon_queue_paused{queue="reports",connection="redis",group="emails,reports"}']);
    }

    public function test_supervisors_and_masters_record_when_they_started()
    {
        $supervisor = new Supervisor(new SupervisorOptions('host-abcd:supervisor-1', 'redis'));
        $master = new MasterSupervisor;

        $this->travel(90)->seconds();

        resolve(SupervisorRepository::class)->update($supervisor);
        resolve(MasterSupervisorRepository::class)->update($master);

        $this->assertSame(static::NOW, resolve(SupervisorRepository::class)->find('host-abcd:supervisor-1')->started_at);
        $this->assertSame(static::NOW, resolve(MasterSupervisorRepository::class)->find($master->name)->started_at);
    }

    #[DefineEnvironment('enablePrometheus')]
    public function test_a_scrape_does_not_write_to_redis()
    {
        if (getenv('REDIS_CLUSTER_HOSTS_AND_PORTS')) {
            $this->markTestSkipped('Comparing every key needs a single Redis node.');
        }

        Queue::push(new Jobs\BasicJob);
        $this->work();
        Queue::push(new Jobs\BasicJob);

        $this->seedMetrics();
        $this->seedSupervisors();
        $this->seedRestarts();

        $before = $this->redisState();

        $this->get('/horizon/prometheus')->assertOk()->assertSee('horizon_queue_length');

        $this->assertNotEmpty($before);
        $this->assertSame($before, $this->redisState());
    }

    public function test_failure_groups_are_counted_by_state_without_writing_to_redis()
    {
        $groups = resolve(FailureGroupRepository::class);

        foreach (['Card declined', 'Timed out', 'Not found'] as $message) {
            $groups->record($fingerprint = new FailureFingerprint('App\Jobs\SendInvoice', RuntimeException::class, $message, 'app/Jobs/SendInvoice.php:12'), uniqid(), 'default');
        }

        $groups->resolve($fingerprint->hash);

        $before = getenv('REDIS_CLUSTER_HOSTS_AND_PORTS') ? null : $this->redisState();

        $samples = $this->samples();

        $this->assertSame('2', $samples['horizon_failure_groups{state="open"}']);
        $this->assertSame('1', $samples['horizon_failure_groups{state="resolved"}']);
        $this->assertTrue(is_null($before) || $before === $this->redisState());

        config(['horizon.failure_groups.enabled' => false]);

        $this->assertStringNotContainsString('horizon_failure_groups', $this->export());
    }

    public function test_the_grafana_dashboard_can_be_published()
    {
        $paths = ServiceProvider::pathsToPublish(HorizonServiceProvider::class, 'horizon-grafana');

        $this->assertSame([base_path('grafana/horizon-dashboard.json'), base_path('grafana/README.md')], array_values($paths));

        foreach (array_keys($paths) as $source) {
            $this->assertFileExists($source);
        }
    }

    public function test_the_grafana_dashboard_only_queries_exported_metrics()
    {
        $this->seedMetrics();
        $this->seedSupervisors();
        $this->seedQueues();
        $this->seedJobLists();
        $this->seedRestarts();

        preg_match_all('/^# TYPE (\S+) /m', $this->export(), $exported);

        $dashboard = json_decode(file_get_contents(__DIR__.'/../../resources/grafana/horizon-dashboard.json'), true, 512, JSON_THROW_ON_ERROR);

        $panels = collect($dashboard['panels'])->flatMap(fn ($panel) => [$panel, ...($panel['panels'] ?? [])]);

        $queries = $panels->flatMap(fn ($panel) => array_column($panel['targets'] ?? [], 'expr'))
            ->merge(collect($dashboard['templating']['list'])->flatMap(fn ($variable) => [
                $variable['definition'] ?? '', $variable['query']['query'] ?? '',
            ]));

        preg_match_all('/\bhorizon_[a-zA-Z0-9_:]*/', $queries->implode("\n"), $used);

        $this->assertNotEmpty($used[0]);
        $this->assertSame([], array_values(array_diff(array_unique($used[0]), $exported[1])));
    }

    /**
     * Get the current export.
     *
     * @return string
     */
    protected function export()
    {
        return resolve(ExportsMeasurements::class)->export();
    }

    /**
     * Get the value of each sample of the current export, keyed by its name and labels.
     *
     * @return array<string, string>
     */
    protected function samples()
    {
        preg_match_all('/^([a-zA-Z_:][a-zA-Z0-9_:]*(?:\{.*\})?) (\S+)$/m', $this->export(), $matches);

        return array_combine($matches[1], $matches[2]);
    }

    /**
     * Seed the metrics of two job classes and two queues, half of them before a snapshot.
     *
     * @return void
     */
    protected function seedMetrics()
    {
        $metrics = resolve(MetricsRepository::class);

        $metrics->incrementJob('App\Jobs\SendMail', 1500, ['peak_memory' => 20000000, 'heap_growth' => 4096, 'cpu' => 300]);
        $metrics->incrementQueue('default', 1500, ['peak_memory' => 20000000, 'heap_growth' => 4096, 'cpu' => 300]);
        $metrics->recordWait('App\Jobs\SendMail', 'default', 2000);
        $metrics->incrementCounter('App\Jobs\SendMail', 'default', 'failed');
        $metrics->incrementCounter('App\Jobs\SendMail', 'default', 'released');
        $metrics->incrementCounter('App\Jobs\SendMail', 'default', 'timed_out');

        $metrics->snapshot();

        $metrics->incrementJob('App\Jobs\SendMail', 500, ['peak_memory' => 10000000, 'heap_growth' => -1024, 'cpu' => 100]);
        $metrics->incrementQueue('default', 500, ['peak_memory' => 10000000, 'heap_growth' => -1024, 'cpu' => 100]);
        $metrics->recordWait('App\Jobs\SendMail', 'default', 1000);
        $metrics->incrementCounter('App\Jobs\SendMail', 'default', 'released');

        $metrics->incrementJob('App\Jobs\ProcessPodcast', 2500);
        $metrics->incrementQueue('high', 2500);
    }

    /**
     * Seed two running supervisors of a running and a paused master supervisor.
     *
     * @return void
     */
    protected function seedSupervisors()
    {
        $this->seedSupervisor('host-abcd:supervisor-1', ['redis:default' => 3], 'default', 31457280, static::NOW - 3600);
        $this->seedSupervisor('host-abcd:supervisor-2', ['redis:high,low' => 2], 'high,low', 20971520, static::NOW - 1800);

        $this->seedMaster('host-abcd', 'running', ['host-abcd:supervisor-1', 'host-abcd:supervisor-2'], 41943040, static::NOW - 7200);
        $this->seedMaster('host-efgh', 'paused', [], 10485760, static::NOW - 60);
    }

    /**
     * Seed the record of a running supervisor.
     *
     * @param  string  $name
     * @param  array<string, int>  $processes
     * @param  string  $queue
     * @param  int  $memory
     * @param  int  $startedAt
     * @return void
     */
    protected function seedSupervisor($name, array $processes, $queue, $memory = 31457280, $startedAt = self::NOW)
    {
        Redis::connection('horizon')->hmset('supervisor:'.$name, [
            'name' => $name,
            'master' => explode(':', $name)[0],
            'pid' => 1001,
            'status' => 'running',
            'processes' => json_encode($processes),
            'options' => json_encode(['connection' => 'redis', 'queue' => $queue]),
            'memory' => $memory,
            'memory_limit' => 134217728,
            'started_at' => $startedAt,
        ]);

        Redis::connection('horizon')->zadd('supervisors', static::NOW, $name);
    }

    /**
     * Seed the record of a master supervisor.
     *
     * @param  string  $name
     * @param  string  $status
     * @param  array<int, string>  $supervisors
     * @param  int  $memory
     * @param  int  $startedAt
     * @return void
     */
    protected function seedMaster($name, $status, array $supervisors, $memory, $startedAt)
    {
        Redis::connection('horizon')->hmset('master:'.$name, [
            'name' => $name,
            'environment' => 'production',
            'pid' => 1000,
            'status' => $status,
            'supervisors' => json_encode($supervisors),
            'memory' => $memory,
            'memory_limit' => 67108864,
            'started_at' => $startedAt,
        ]);

        Redis::connection('horizon')->zadd('masters', static::NOW, $name);
    }

    /**
     * Seed ready, reserved and delayed jobs on the queues.
     *
     * @return void
     */
    protected function seedQueues()
    {
        $queue = app('queue')->connection('redis');

        $redis = $queue->getConnection();

        $key = fn ($name) => (fn () => method_exists(parent::class, 'getQueueRedisKey')
            ? $this->getQueueRedisKey($name)
            : $this->getQueue($name))->call($queue);

        $redis->rpush($key('default'), json_encode(['uuid' => 'a', 'pushedAt' => static::NOW - 12.5]));
        $redis->rpush($key('default'), json_encode(['uuid' => 'b', 'pushedAt' => static::NOW - 2]));
        $redis->rpush($key('high'), json_encode(['uuid' => 'c', 'pushedAt' => static::NOW - 4]));
        $redis->zadd($key('default').':reserved', static::NOW + 60, 'd');
        $redis->zadd($key('low').':delayed', static::NOW + 30, 'e');
        $redis->zadd($key('low').':delayed', static::NOW + 40, 'f');
    }

    /**
     * Seed the job lists of the dashboard.
     *
     * @return void
     */
    protected function seedJobLists()
    {
        $lists = ['pending_jobs' => 3, 'completed_jobs' => 5, 'failed_jobs' => 1, 'silenced_jobs' => 2, 'recent_jobs' => 8, 'recent_failed_jobs' => 1];

        foreach ($lists as $list => $count) {
            for ($i = 0; $i < $count; $i++) {
                Redis::connection('horizon')->zadd($list, -(static::NOW - 10), $list.'-'.$i);
            }
        }
    }

    /**
     * Seed the worker restarts of the running supervisors and one that is gone.
     *
     * @return void
     */
    protected function seedRestarts()
    {
        $insights = resolve(InsightsRepository::class);

        $insights->recordRestart('host-abcd:supervisor-1', 'default', 'memory', 140000000, 12);
        $insights->recordRestart('host-abcd:supervisor-1', 'default', 'max_jobs');
        $insights->recordRestart('host-abcd:supervisor-1', 'default', 'memory');
        $insights->recordRestart('host-abcd:supervisor-2', 'high,low', 'crashed');
        $insights->recordRestart('host-gone:supervisor-1', 'default', 'crashed');
    }

    /**
     * Get every key of the Redis database with its serialized value and whether it expires.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    protected function redisState()
    {
        $client = Redis::connection()->client();

        $command = fn (...$arguments) => $client instanceof ClientInterface
            ? $client->executeRaw($arguments)
            : $client->rawCommand(...$arguments);

        $keys = $command('KEYS', '*');

        sort($keys);

        return collect($keys)->mapWithKeys(fn ($key) => [
            $key => [$command('DUMP', $key), $command('PTTL', $key) > 0],
        ])->all();
    }

    /**
     * Enable the Prometheus endpoint.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function enablePrometheus($app)
    {
        $app['config']->set('horizon.prometheus.enabled', true);
    }
}
