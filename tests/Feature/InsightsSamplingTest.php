<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Events\SupervisorLooped;
use Laravel\Horizon\Listeners\SampleInsights;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\ProcessPool;
use Laravel\Horizon\ProcessResources;
use Laravel\Horizon\Supervisor;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\Tests\IntegrationTest;
use Laravel\Horizon\WorkerProcess;
use Mockery;

class InsightsSamplingTest extends IntegrationTest
{
    const MB = 1024 * 1024;

    /**
     * The start of the trend bucket the tests sample in.
     *
     * @var int
     */
    protected $bucket = 1700000100;

    protected function setUp(): void
    {
        parent::setUp();

        config(['horizon.insights.enabled' => true]);

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($this->bucket));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_supervisors_sample_their_workers_every_ten_seconds()
    {
        $this->readings([
            [101 => ['memory' => 100 * self::MB, 'cpu' => 10.0], 102 => ['memory' => 50 * self::MB, 'cpu' => 4.0]],
            // 102 has exited and 103 started since the last sample...
            [101 => ['memory' => 120 * self::MB, 'cpu' => 13.0], 103 => ['memory' => 40 * self::MB, 'cpu' => 1.0]],
        ]);

        $supervisor = $this->supervisor('risa:supervisor-1', ['default' => 2]);

        $this->sample($supervisor);
        $this->sample($supervisor, 5);
        $this->sample($supervisor, 5);

        $resources = resolve(InsightsRepository::class)->workerResources();
        $index = array_search($this->bucket, $resources['labels']);

        // The average total memory of the two samples, and (3 + 1) CPU seconds in 10 seconds of wall time...
        $this->assertSame(155 * self::MB, $resources['memory'][$index]);
        $this->assertEqualsWithDelta(0.4, $resources['cpu'][$index], 0.0001);
        $this->assertNull($resources['memory'][$index - 1]);
        $this->assertNull($resources['cpu'][$index - 1]);
        $this->assertSame(155 * self::MB, $resources['supervisors']->{'risa:supervisor-1'}['memory'][$index]);
    }

    public function test_the_fleet_is_the_sum_of_its_supervisors()
    {
        $this->readings([
            [101 => ['memory' => 100 * self::MB, 'cpu' => 10.0]],
            [201 => ['memory' => 10 * self::MB, 'cpu' => 1.0]],
            [101 => ['memory' => 100 * self::MB, 'cpu' => 12.0]],
        ]);

        $first = $this->supervisor('risa:supervisor-1', ['default' => 1]);
        $second = $this->supervisor('risa:supervisor-2', ['emails' => 1]);

        $this->sample($first);
        $this->sample($second);
        $this->sample($first, 10);

        $resources = resolve(InsightsRepository::class)->workerResources();
        $index = array_search($this->bucket, $resources['labels']);

        // The second supervisor has a single sample, so no CPU time yet...
        $this->assertSame(110 * self::MB, $resources['memory'][$index]);
        $this->assertEqualsWithDelta(0.2, $resources['cpu'][$index], 0.0001);
    }

    public function test_supervisor_memory_and_workers_per_queue_are_sampled()
    {
        $this->readings([[], []]);

        $supervisor = $this->supervisor('risa:supervisor-1', ['default' => 3, 'emails' => 1], 20.0);
        $this->sample($supervisor);

        $supervisor = $this->supervisor('risa:supervisor-1', ['default' => 1, 'emails' => 1], 30.0);
        $this->sample($supervisor, 10);

        $master = Mockery::mock(MasterSupervisor::class);
        $master->name = 'risa';
        $master->shouldReceive('memoryUsage')->andReturn(12.0);
        resolve(SampleInsights::class)->master(new MasterSupervisorLooped($master));

        $insights = resolve(InsightsRepository::class)->supervisorInsights();
        $index = array_search($this->bucket, $insights['labels']);

        $this->assertSame(['risa:supervisor-1'], array_column($insights['supervisors'], 'name'));
        $this->assertSame(gethostname(), $insights['supervisors'][0]['host']);
        $this->assertSame(128 * self::MB, $insights['supervisors'][0]['limit']);
        $this->assertSame(30 * self::MB, $insights['supervisors'][0]['memory'][$index]);
        $this->assertNull($insights['supervisors'][0]['memory'][$index - 1]);

        $this->assertSame([['name' => 'risa', 'host' => gethostname(), 'limit' => 64 * self::MB]], array_map(
            fn ($master) => array_diff_key($master, ['memory' => true]), $insights['masters']
        ));
        $this->assertSame(12 * self::MB, $insights['masters'][0]['memory'][$index]);

        $this->assertEquals([2, 1], [$insights['workers']->default[$index], $insights['workers']->emails[$index]]);
        $this->assertNull($insights['workers']->default[$index - 1]);
    }

    public function test_nothing_is_sampled_when_insights_are_disabled()
    {
        config(['horizon.insights.enabled' => false]);

        $this->readings([]);

        $this->sample($this->supervisor('risa:supervisor-1', ['default' => 1]));

        $this->assertSame([], array_filter(resolve(InsightsRepository::class)->workerResources()['memory']));
    }

    public function test_supervisors_and_masters_store_their_memory_and_limit()
    {
        config(['horizon.memory_limit' => '1G']);

        $master = new MasterSupervisor;
        $master->name = 'risa';
        resolve(MasterSupervisorRepository::class)->update($master);

        $options = new SupervisorOptions('risa:supervisor-1', 'redis');
        $options->memory = '512M';
        resolve(SupervisorRepository::class)->update(new Supervisor($options));

        $master = resolve(MasterSupervisorRepository::class)->find('risa');
        $supervisor = resolve(SupervisorRepository::class)->find('risa:supervisor-1');

        $this->assertGreaterThan(self::MB, $master->memory);
        $this->assertSame(1024 * self::MB, $master->memory_limit);
        $this->assertGreaterThan(self::MB, $supervisor->memory);
        $this->assertSame(512 * self::MB, $supervisor->memory_limit);
    }

    /**
     * Let the process resource reader return the given readings, one per call.
     *
     * @param  array  $readings
     * @return void
     */
    protected function readings(array $readings)
    {
        $resources = Mockery::mock(ProcessResources::class);
        $resources->shouldReceive('get')->times(count($readings))->andReturnValues($readings);

        $this->app->instance(ProcessResources::class, $resources);
    }

    /**
     * Get a supervisor with the given number of workers per queue.
     *
     * @param  string  $name
     * @param  array<string, int>  $workers
     * @param  float  $memory
     * @return \Laravel\Horizon\Supervisor
     */
    protected function supervisor($name, array $workers, $memory = 20.0)
    {
        $supervisor = Mockery::mock(Supervisor::class);
        $supervisor->name = $name;
        $supervisor->options = new SupervisorOptions($name, 'redis');
        $supervisor->shouldReceive('memoryUsage')->andReturn($memory);

        $supervisor->processPools = collect($workers)->map(function ($count, $queue) {
            $processes = collect(range(1, $count))->map(function () {
                return tap(Mockery::mock(WorkerProcess::class), fn ($process) => $process->shouldReceive('getPid')->andReturn(random_int(100, 999)));
            });

            $pool = Mockery::mock(ProcessPool::class);
            $pool->shouldReceive('queue')->andReturn($queue);
            $pool->shouldReceive('processes')->andReturn($processes);
            $pool->shouldReceive('runningProcesses')->andReturn($processes);

            return $pool;
        })->values();

        return $supervisor;
    }

    /**
     * Let the given supervisor loop after the given number of seconds.
     *
     * @param  \Laravel\Horizon\Supervisor  $supervisor
     * @param  int  $seconds
     * @return void
     */
    protected function sample($supervisor, $seconds = 0)
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds($seconds));

        resolve(SampleInsights::class)->handle(new SupervisorLooped($supervisor));
    }
}
