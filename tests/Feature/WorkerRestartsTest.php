<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Queue\WorkerStopReason;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\ProcessPool;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\Tests\IntegrationTest;
use Laravel\Horizon\WorkerCommandString;

class WorkerRestartsTest extends IntegrationTest
{
    /**
     * The process pools started by the test.
     *
     * @var array<int, \Laravel\Horizon\ProcessPool>
     */
    protected $pools = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['horizon.insights.enabled' => true]);
    }

    protected function tearDown(): void
    {
        foreach ($this->pools as $pool) {
            $pool->processes()->each->stop();
            $pool->terminatingProcesses()->each(fn ($process) => $process['process']->stop());
        }

        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_worker_that_exits_on_its_own_is_recorded_as_crashed()
    {
        $pool = $this->pool('exit 3');

        $this->exitAndMonitor($pool);

        $this->assertSame(1, $this->restarts('crashed'));
        $this->assertSame(0, $this->restarts('memory'));
        $this->assertSame([[
            'supervisor' => 'risa:supervisor-1',
            'queue' => 'default',
            'reasons' => ['memory' => 0, 'timed_out' => 0, 'max_jobs' => 0, 'max_time' => 0, 'crashed' => 1],
            'memory' => null,
            'jobs' => null,
        ]], resolve(InsightsRepository::class)->restartsBySupervisor()['groups']);
    }

    public function test_a_worker_that_exceeds_its_memory_limit_is_recorded_from_its_exit_code()
    {
        $this->exitAndMonitor($this->pool('exit 12'));

        $this->assertSame(1, $this->restarts('memory'));
        $this->assertSame(0, $this->restarts('crashed'));
    }

    public function test_the_reason_and_figures_reported_by_the_worker_are_recorded()
    {
        $pool = $this->pool('exit 0');

        $this->exitAndMonitor($pool, function ($pid) {
            resolve(InsightsRepository::class)->reportWorkerStop($pid, [
                'status' => 0, 'reason' => 'max_jobs', 'memory' => 100 * 1024 * 1024, 'jobs' => 500,
            ]);
        });

        $this->assertSame(1, $this->restarts('max_jobs'));

        $group = resolve(InsightsRepository::class)->restartsBySupervisor()['groups'][0];

        $this->assertSame(100 * 1024 * 1024, $group['memory']);
        $this->assertEquals(500, $group['jobs']);
    }

    public function test_workers_stopped_on_purpose_are_not_recorded()
    {
        $pool = $this->pool('exit 0');

        // Interrupted by a signal, or told to restart...
        $this->exitAndMonitor($pool, function ($pid) {
            resolve(InsightsRepository::class)->reportWorkerStop($pid, ['status' => 0, 'reason' => 'interrupted', 'memory' => null, 'jobs' => null]);
        });

        // A clean exit without a reason...
        $this->exitAndMonitor($pool);

        $this->assertSame([], (array) resolve(InsightsRepository::class)->restarts()['reasons']);
    }

    public function test_workers_terminated_by_scaling_down_or_restarting_the_pool_are_not_recorded()
    {
        $pool = $this->pool('sleep 30');

        $pool->restart();
        $pool->scale(0);

        $this->waitUntil(fn () => $pool->terminatingProcesses()->isEmpty());

        $pool->monitor();

        $this->assertSame([], (array) resolve(InsightsRepository::class)->restarts()['reasons']);
    }

    public function test_nothing_is_recorded_when_insights_are_disabled()
    {
        config(['horizon.insights.enabled' => false]);

        $this->exitAndMonitor($this->pool('exit 3'));

        $this->assertSame([], (array) resolve(InsightsRepository::class)->restarts()['reasons']);
    }

    public function test_horizon_workers_report_why_they_stop()
    {
        if (! property_exists(WorkerStopping::class, 'reason')) {
            $this->markTestSkipped('Laravel does not report why workers stop.');
        }

        $event = new WorkerStopping(0, new WorkerOptions, WorkerStopReason::MaxTimeExceeded);

        event($event);
        $this->assertNull(resolve(InsightsRepository::class)->pullWorkerStop(getmypid()));

        $argv = $_SERVER['argv'];
        $_SERVER['argv'][1] = 'horizon:work';

        try {
            event($event);
        } finally {
            $_SERVER['argv'] = $argv;
        }

        $report = resolve(InsightsRepository::class)->pullWorkerStop(getmypid());

        $this->assertSame(['status' => 0, 'reason' => 'max_time'], array_intersect_key($report, ['status' => 0, 'reason' => 0]));
        $this->assertNull(resolve(InsightsRepository::class)->pullWorkerStop(getmypid()));
    }

    /**
     * Get a process pool with one worker running the given shell command.
     *
     * @param  string  $command
     * @return \Laravel\Horizon\ProcessPool
     */
    protected function pool($command)
    {
        WorkerCommandString::$command = 'exec sh -c '.escapeshellarg($command).' --';

        $pool = $this->pools[] = new ProcessPool(new SupervisorOptions('risa:supervisor-1', 'redis'));

        $pool->scale(1);
        $pool->monitor();

        return $pool;
    }

    /**
     * Wait for the worker of the pool to exit, then monitor the pool once its cooldown is over.
     *
     * @param  \Laravel\Horizon\ProcessPool  $pool
     * @param  \Closure|null  $exited
     * @return void
     */
    protected function exitAndMonitor(ProcessPool $pool, $exited = null)
    {
        $process = $pool->processes()->first();

        $this->waitUntil(fn () => ! $process->isRunning());

        if ($exited) {
            $exited($process->pid);
        }

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(2));

        $pool->monitor();
    }

    /**
     * Wait until the given condition is true.
     *
     * @param  \Closure  $condition
     * @return void
     */
    protected function waitUntil($condition)
    {
        $start = microtime(true);

        while (! $condition() && microtime(true) - $start < 10) {
            usleep(20 * 1000);
        }

        $this->assertTrue($condition());
    }

    /**
     * Get the number of restarts for the given reason in the current bucket.
     *
     * @param  string  $reason
     * @return int|null
     */
    protected function restarts($reason)
    {
        $restarts = resolve(InsightsRepository::class)->restarts();

        return $restarts['reasons']->{$reason}[array_search(
            intdiv(CarbonImmutable::now()->getTimestamp(), 900) * 900, $restarts['labels']
        )] ?? null;
    }
}
