<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Events\JobsMigrated;
use Laravel\Horizon\Locks\InsightRepository;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\LockStats;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;

class JobChecksTest extends AlertTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        InsightRepository::resumeWrites();

        config([
            'horizon.insights.enabled' => true,
            'horizon.env' => 'production',
            'horizon.defaults' => [],
            'horizon.environments' => [
                'production' => [
                    'supervisor-1' => ['connection' => 'redis', 'queue' => ['default'], 'maxProcesses' => 1, 'timeout' => 60],
                    'supervisor-2' => ['connection' => 'redis', 'queue' => ['reports'], 'maxProcesses' => 1, 'timeout' => 120],
                ],
            ],
            'queue.connections.redis.retry_after' => 90,
        ]);
    }

    public function test_worker_crash_loop_fires_when_workers_crash_too_often_in_the_window()
    {
        $this->onlyCheck('worker_crash_loop');
        $this->workPools(['redis:default' => 3]);

        $this->runChecks();
        $this->restart('crashed', 4);
        $this->restart('memory', 3);
        $this->travel(60)->seconds();
        $this->runChecks();
        $this->assertSame([], $this->keysOf('worker_crash_loop'));

        $this->restart('crashed', 1);
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['worker_crash_loop:master-1:supervisor-1'], $this->keysOf('worker_crash_loop'));
        $this->assertSame('critical', $this->states()['worker_crash_loop:master-1:supervisor-1']->alert->severity);
        $this->assertSame(5, $this->states()['worker_crash_loop:master-1:supervisor-1']->alert->context['restarts']);
    }

    public function test_worker_crash_loop_is_not_running_without_insights()
    {
        config(['horizon.insights.enabled' => false]);
        $this->onlyCheck('worker_crash_loop');

        $this->runChecks();

        $this->assertStringContainsString('horizon.insights.enabled', app(AlertRepository::class)->checkStatuses()['worker_crash_loop']['unavailable']);
    }

    public function test_memory_restarts_names_the_jobs_of_the_supervisors_queues_with_the_most_heap_growth()
    {
        $this->onlyCheck('memory_restarts', ['threshold' => 3]);
        $this->workPools(['redis:default' => 3]);

        Queue::push(new BasicJob);
        Queue::push(new BasicJob, '', 'other');
        Queue::push(new LeakyJob);
        Queue::push(new LeakyJob, '', 'other');

        app(MetricsRepository::class)->incrementJob(BasicJob::class, 10, ['peak_memory' => 50 << 20, 'heap_growth' => 1 << 20, 'cpu' => 1.0]);
        app(MetricsRepository::class)->incrementJob(LeakyJob::class, 10, ['peak_memory' => 90 << 20, 'heap_growth' => 8 << 20, 'cpu' => 1.0]);

        $this->runChecks();
        $this->restart('memory', 3);
        $this->travel(60)->seconds();
        $this->runChecks();

        $alert = $this->states()['memory_restarts:master-1:supervisor-1']->alert;

        $this->assertSame('warning', $alert->severity);
        $this->assertSame([LeakyJob::class, BasicJob::class], $alert->context['jobs']);
        $this->assertStringContainsString(LeakyJob::class.' (8 MB per job)', $alert->summary);
    }

    public function test_memory_restarts_can_be_turned_off()
    {
        $this->onlyCheck('memory_restarts', ['enabled' => false, 'threshold' => 1]);
        $this->workPools(['redis:default' => 3]);

        $this->runChecks();
        $this->restart('memory', 3);
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame([], $this->keysOf('memory_restarts'));
    }

    public function test_job_timeout_fires_per_job_class_with_overrides()
    {
        $this->onlyCheck('job_timeout', ['jobs' => ['App\Jobs\Slow' => 0, 'App\Jobs\Patient' => 10]]);

        $this->runChecks();
        $this->timeOut('App\Jobs\Import', 5);
        $this->timeOut('App\Jobs\Export', 4);
        $this->timeOut('App\Jobs\Slow', 9);
        $this->timeOut('App\Jobs\Patient', 9);
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['job_timeout:App\Jobs\Import'], $this->keysOf('job_timeout'));
        $this->assertSame(5, $this->states()['job_timeout:App\Jobs\Import']->alert->context['timeouts']);
    }

    public function test_reservation_expired_reports_each_queue_once_with_a_count_and_the_timeout_at_fault()
    {
        $this->onlyCheck('reservation_expired');
        config(['horizon.alerts.checks.job_timeout.enabled' => true]);

        $this->expire('default', ['job-1' => 120, 'job-2' => 120, 'job-3' => null]);
        $this->expire('reports', ['job-4' => null]);

        $this->runChecks();

        $default = $this->states()['reservation_expired:redis:default']->alert;
        $this->assertSame('critical', $default->severity);
        $this->assertSame(2, $default->context['jobs']);
        $this->assertSame('job', $default->context['timeout']);
        $this->assertStringContainsString('App\Jobs\Import has a timeout of 120s', $default->summary);

        $reports = $this->states()['reservation_expired:redis:reports']->alert;
        $this->assertSame(1, $reports->context['jobs']);
        $this->assertSame('supervisor', $reports->context['timeout']);
        $this->assertStringContainsString('timeout of the supervisor serving it (120s)', $reports->summary);
    }

    public function test_reservation_expired_leaves_jobs_that_timed_out_first_to_job_timeout_and_skips_stopped_jobs()
    {
        $this->onlyCheck('reservation_expired');
        config(['horizon.alerts.checks.job_timeout.enabled' => true]);

        app(JobRepository::class)->markAsStopped('job-2');

        $this->expire('default', ['job-1' => null, 'job-2' => 120]);

        $this->runChecks();
        $this->assertSame([], $this->keysOf('reservation_expired'));

        config(['horizon.alerts.checks.job_timeout.enabled' => false]);
        $this->runChecks();

        $this->assertSame(1, $this->states()['reservation_expired:redis:default']->alert->context['jobs']);
        $this->assertNull($this->states()['reservation_expired:redis:default']->alert->context['timeout']);
    }

    public function test_stranded_lock_fires_once_per_job_class_for_locks_that_outlived_their_job()
    {
        $this->onlyCheck('stranded_lock');

        $this->strandedLock('lock-1', 'App\Jobs\Import', 'job-1', Carbon::now()->getTimestamp() - 301);
        $this->strandedLock('lock-2', 'App\Jobs\Import', 'job-2', Carbon::now()->getTimestamp() - 400);
        $this->strandedLock('lock-3', 'App\Jobs\Export', 'job-3', Carbon::now()->getTimestamp() - 100);

        $this->runChecks();

        $this->assertSame(['stranded_lock:App\Jobs\Import'], $this->keysOf('stranded_lock'));
        $this->assertSame(2, $this->states()['stranded_lock:App\Jobs\Import']->alert->context['locks']);
        $this->assertSame('critical', $this->states()['stranded_lock:App\Jobs\Import']->alert->severity);
    }

    public function test_lock_checks_are_not_running_without_lock_insights()
    {
        config(['horizon.lock_insights' => false]);
        $this->onlyCheck('stranded_lock');
        config(['horizon.alerts.checks.limiter_drop.enabled' => true]);

        $this->runChecks();

        $statuses = app(AlertRepository::class)->checkStatuses();
        $this->assertStringContainsString('horizon.lock_insights', $statuses['stranded_lock']['unavailable']);
        $this->assertStringContainsString('horizon.lock_insights', $statuses['limiter_drop']['unavailable']);
    }

    public function test_limiter_drop_fires_when_the_middleware_dropped_too_many_jobs_in_the_window()
    {
        $this->onlyCheck('limiter_drop');

        $this->limit('rate_limited', 'uploads', 'App\Jobs\Upload', 'dropped', 10);
        $this->limit('overlap', 'reports', 'App\Jobs\Report', 'dropped', 9);
        $this->limit('rate_limited', 'emails', 'App\Jobs\Email', 'released', 50);

        $this->runChecks();

        $this->assertSame(['limiter_drop:rate_limited:uploads'], $this->keysOf('limiter_drop'));
        $this->assertSame(10, $this->states()['limiter_drop:rate_limited:uploads']->alert->context['dropped']);
    }

    public function test_limiter_drop_groups_are_keyed_by_limiter_with_an_optional_kind_or_by_job_class()
    {
        $this->limit('rate_limited', 'uploads', 'App\Jobs\Upload', 'dropped', 5);

        foreach ([
            [['rate_limiter:uploads' => 5, 'uploads' => 50], true],
            [['uploads' => 6], false],
            [['App\Jobs\Upload' => 5], true],
            [['overlap:uploads' => 5], false],
            [['uploads' => 0, 'App\Jobs\Upload' => 1], false],
        ] as [$groups, $fires]) {
            $this->onlyCheck('limiter_drop', ['groups' => $groups]);
            app(AlertRepository::class)->forget('limiter_drop:rate_limited:uploads');

            $this->runChecks();

            $this->assertSame($fires ? ['limiter_drop:rate_limited:uploads'] : [], $this->keysOf('limiter_drop'), json_encode($groups));
        }
    }

    public function test_limiter_drop_reports_an_open_circuit_when_asked_to()
    {
        $this->limit('throttle', 'payments', 'App\Jobs\Pay', 'released', 4);
        $this->limit('throttle', 'payments', 'App\Jobs\Pay', 'exceptions', 1);

        $this->onlyCheck('limiter_drop');
        $this->runChecks();
        $this->assertSame([], $this->keysOf('limiter_drop'), 'circuit_open is off by default.');

        $this->onlyCheck('limiter_drop', ['circuit_open' => 3]);
        $this->runChecks();

        $this->assertSame(['limiter_drop:circuit:payments'], $this->keysOf('limiter_drop'));
        $this->assertSame(3, $this->states()['limiter_drop:circuit:payments']->alert->context['held_back']);
    }

    /**
     * Record worker restarts of the fake supervisor.
     *
     * @param  string  $reason
     * @param  int  $times
     * @return void
     */
    protected function restart($reason, $times)
    {
        foreach (range(1, $times) as $time) {
            app(InsightsRepository::class)->recordRestart('master-1:supervisor-1', 'default', $reason);
        }
    }

    /**
     * Record timed out jobs in the metrics.
     *
     * @param  string  $job
     * @param  int  $times
     * @return void
     */
    protected function timeOut($job, $times)
    {
        foreach (range(1, $times) as $time) {
            app(MetricsRepository::class)->incrementCounter($job, 'default', 'timed_out');
        }
    }

    /**
     * Put the given reserved jobs back on their queue as retry_after ran out, keyed by ID with their timeout.
     *
     * @param  string  $queue
     * @param  array<string, int|null>  $jobs
     * @return void
     */
    protected function expire($queue, array $jobs)
    {
        $payloads = collect($jobs)->map(fn ($timeout, $id) => json_encode([
            'uuid' => $id, 'id' => $id, 'displayName' => 'App\Jobs\Import', 'timeout' => $timeout, 'attempts' => 1,
        ]))->values()->all();

        event((new JobsMigrated($payloads))->connection('redis')->queue($queue)->from("queues:{$queue}:reserved"));
    }

    /**
     * Hold a lock whose job completed at the given time.
     *
     * @param  string  $key
     * @param  string  $job
     * @param  string  $id
     * @param  int  $completedAt
     * @return void
     */
    protected function strandedLock($key, $job, $id, $completedAt)
    {
        Cache::lock($key, 0, 'owner-'.$key)->get();

        Redis::connection('horizon')->hmset($id, ['id' => $id, 'status' => 'completed', 'completed_at' => $completedAt]);

        app(LockIndex::class)->put([
            'kind' => 'unique', 'key' => $key, 'owner' => 'owner-'.$key, 'job' => $job,
            'unique_id' => $key, 'job_id' => $id, 'connection' => 'redis', 'queue' => 'default',
            'held_since' => $completedAt - 10, 'expires_at' => null, 'until_processing' => false, 'linked' => true,
        ]);
    }

    /**
     * Record outcomes of Horizon's drop-in job middleware.
     *
     * @param  string  $type
     * @param  string  $name
     * @param  string  $job
     * @param  string  $outcome
     * @param  int  $times
     * @return void
     */
    protected function limit($type, $name, $job, $outcome, $times)
    {
        foreach (range(1, $times) as $time) {
            app(LockStats::class)->recordLimit($type, $name, $job, $outcome);
        }
    }
}

class LeakyJob
{
    public function handle()
    {
        //
    }
}
