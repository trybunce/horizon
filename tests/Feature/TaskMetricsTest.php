<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Exception;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\ScheduledTask;
use Laravel\Horizon\Tests\IntegrationTest;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class TaskMetricsTest extends IntegrationTest
{
    /**
     * The minute the tests start in.
     *
     * @var int
     */
    protected $minute = 1796119200;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::createFromTimestamp($this->minute));
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('cache.default', 'array');
    }

    public function test_commands_shell_commands_and_named_callbacks_count_like_jobs()
    {
        $schedule = $this->app->make(Schedule::class);

        $command = $schedule->command('inspire')->hourlyAt(30);
        $shell = $schedule->exec('ls -la')->hourlyAt(30);
        $schedule->call(fn () => null)->name('named')->everyMinute();
        $schedule->call(fn () => null)->everyMinute();
        $schedule->job(Jobs\BasicJob::class)->everyMinute();
        $schedule->call(fn () => null)->name('skipped')->everyMinute()->when(false);
        $schedule->call(fn () => null)->name('paused')->everyMinute();

        resolve(ScheduleRepository::class)->pause(ScheduledTask::id($schedule->events()[6]));

        event(new ScheduledTaskStarting($command));
        $command->exitCode = 0;
        event(new ScheduledTaskFinished($command, 1.5));

        event(new ScheduledTaskStarting($shell));
        $shell->exitCode = 2;
        event(new ScheduledTaskFinished($shell, 0.5));
        event(new ScheduledTaskFailed($shell, new Exception('Scheduled command [ls -la] failed with exit code [2].'), 0.5));

        event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
        Artisan::call('schedule:run');
        event(new CommandFinished('schedule:run', new ArrayInput([]), new NullOutput, 0));

        $metrics = resolve(MetricsRepository::class);

        $this->assertSame(['ls -la', 'named', 'php artisan inspire'], $metrics->measuredTasks());

        $this->assertSame(1, $metrics->throughputForTask('php artisan inspire'));
        $this->assertEquals(1500, $metrics->runtimeForTask('php artisan inspire'));
        $this->assertSame(0, $metrics->throughputForTask('ls -la'));
        $this->assertSame(1, $metrics->totalsForTask('ls -la')['failed']);
        $this->assertSame(1, $metrics->throughputForTask('named'));
        $this->assertSame(0, $metrics->totalsForTask('named')['failed']);
    }

    public function test_a_task_running_in_the_background_counts_when_it_reports_back()
    {
        $task = $this->app->make(Schedule::class)->command('inspire')->everyMinute()->runInBackground();

        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.01));

        $this->assertSame([], resolve(MetricsRepository::class)->measuredTasks());

        $this->travelTo(CarbonImmutable::createFromTimestamp($this->minute + 30));
        $task->exitCode = 0;
        event(new ScheduledBackgroundTaskFinished($task));

        $this->assertSame(1, resolve(MetricsRepository::class)->throughputForTask('php artisan inspire'));
        $this->assertEquals(30000, resolve(MetricsRepository::class)->runtimeForTask('php artisan inspire'));
    }

    public function test_a_run_requested_from_the_dashboard_counts()
    {
        $task = $this->app->make(Schedule::class)->call(fn () => null)->name('named');

        Artisan::call('horizon:run-scheduled-task', ['task' => ScheduledTask::id($task), 'run' => 'run-1']);

        $this->assertSame(1, resolve(MetricsRepository::class)->throughputForTask('named'));
    }

    public function test_task_snapshots_are_trimmed_to_the_configured_count_and_cleared_with_the_other_metrics()
    {
        config(['horizon.metrics.trim_snapshots.task' => 2]);

        $metrics = resolve(MetricsRepository::class);

        foreach ([1, 2, 3] as $index) {
            $this->travelTo(CarbonImmutable::createFromTimestamp($this->minute + $index * 300));

            $metrics->incrementTask('named', 100 * $index);
            $metrics->incrementTaskCounter('named', 'failed');
            $metrics->snapshot();
        }

        $snapshots = $metrics->snapshotsForTask('named');

        $this->assertCount(2, $snapshots);
        $this->assertSame([1, 1], array_column(array_map(fn ($snapshot) => (array) $snapshot, $snapshots), 'throughput'));
        $this->assertSame([1, 1], array_column(array_map(fn ($snapshot) => (array) $snapshot, $snapshots), 'failed'));
        $this->assertSame($this->minute + 900, end($snapshots)->time);

        $metrics->clear();

        $this->assertSame([], $metrics->measuredTasks());
        $this->assertSame([], $metrics->snapshotsForTask('named'));
    }
}
