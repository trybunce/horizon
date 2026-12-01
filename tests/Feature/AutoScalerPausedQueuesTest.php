<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Laravel\Horizon\AutoScaler;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Supervisor;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\Tests\IntegrationTest;
use Laravel\Horizon\Tests\InteractsWithQueuePausing;
use Mockery;

class AutoScalerPausedQueuesTest extends IntegrationTest
{
    use InteractsWithQueuePausing;

    public function test_scaler_does_not_add_processes_to_a_paused_queue()
    {
        $this->useRedisCacheForQueuePausing();

        app('queue')->pause('redis', 'first');

        [$scaler, $supervisor] = $this->scenario([
            'first' => ['size' => 50, 'runtime' => 50],
            'second' => ['size' => 10, 'runtime' => 10],
        ]);

        $scaler->scale($supervisor);

        $this->assertSame(1, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(2, $supervisor->processPools['second']->totalProcessCount());
    }

    public function test_scaler_only_counts_the_unpaused_queues_of_a_group()
    {
        $this->useRedisCacheForQueuePausing();

        app('queue')->pause('redis', 'first');

        [$scaler, $supervisor] = $this->scenario([
            'first,second' => ['size' => 0, 'runtime' => 0],
            'default' => ['size' => 10, 'runtime' => 10],
        ], [
            'first' => ['size' => 50, 'runtime' => 50],
            'second' => ['size' => 1, 'runtime' => 1],
        ]);

        $scaler->scale($supervisor);

        $this->assertSame(1, $supervisor->processPools['first,second']->totalProcessCount());
        $this->assertSame(2, $supervisor->processPools['default']->totalProcessCount());
    }

    /**
     * Create an auto-scaler and a supervisor with one process per pool.
     *
     * @param  array  $pools
     * @param  array  $groupedQueues
     * @return array{0: \Laravel\Horizon\AutoScaler, 1: \Laravel\Horizon\Supervisor}
     */
    protected function scenario(array $pools, array $groupedQueues = [])
    {
        $queue = Mockery::mock(QueueFactory::class);
        $metrics = Mockery::mock(MetricsRepository::class);

        $options = new SupervisorOptions('name', 'redis', 'default');
        $options->maxProcesses = 10;
        $options->balance = 'auto';

        $supervisor = new Supervisor($options);

        $supervisor->processPools = collect($pools)->mapWithKeys(function ($pool, $name) {
            return [$name => new Fakes\FakePool($name, 1)];
        });

        $queue->shouldReceive('connection')->with('redis')->andReturnSelf();

        collect($pools)->merge($groupedQueues)->each(function ($stats, $name) use ($queue, $metrics) {
            $queue->shouldReceive('readyNow')->with($name)->andReturn($stats['size']);
            $metrics->shouldReceive('runtimeForQueue')->with($name)->andReturn($stats['runtime']);
        });

        return [new AutoScaler($queue, $metrics), $supervisor];
    }
}
