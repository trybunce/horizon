<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\Jobs\RunScheduledTask;
use Laravel\Horizon\ScheduledTask;
use Laravel\Horizon\Tests\IntegrationTest;
use RuntimeException;

class RunScheduledTaskTest extends IntegrationTest
{
    /**
     * The minute the tests start in.
     *
     * @var int
     */
    protected $minute = 1796119200;

    /**
     * The number of times the "counted" task ran.
     *
     * @var int
     */
    public static $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();

        static::$runs = 0;

        $this->travelTo(CarbonImmutable::createFromTimestamp($this->minute));
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('cache.default', 'array');
    }

    public function test_the_task_is_found_by_its_id_in_this_processs_schedule_and_its_run_recorded()
    {
        $task = $this->app->make(Schedule::class)->call(fn () => static::$runs++)->name('counted')->hourly();
        $id = ScheduledTask::id($task);

        resolve(ScheduleRepository::class)->queueRun($id, 'run-1', 'Taylor');

        $this->assertSame(0, Artisan::call('horizon:run-scheduled-task', ['task' => $id, 'run' => 'run-1']));

        $this->assertSame(1, static::$runs);

        $run = resolve(ScheduleRepository::class)->runs($id)['run-1'];
        $this->assertSame('ran', $run['status']);
        $this->assertSame('Taylor', $run['by']);
        $this->assertSame(0, $run['exit_code']);
        $this->assertSame($this->minute, $run['started_at']);
        $this->assertSame(gethostname(), $run['host']);
        $this->assertIsNumeric($run['duration']);
        $this->assertSame([], resolve(ScheduleRepository::class)->marks($id));
    }

    public function test_a_failing_task_records_its_exception()
    {
        $task = $this->app->make(Schedule::class)->call(fn () => throw new RuntimeException('Boom'))->name('breaks');
        $id = ScheduledTask::id($task);

        resolve(ScheduleRepository::class)->queueRun($id, 'run-1', null);

        $this->assertSame(1, Artisan::call('horizon:run-scheduled-task', ['task' => $id, 'run' => 'run-1']));

        $run = resolve(ScheduleRepository::class)->runs($id)['run-1'];
        $this->assertSame('failed', $run['status']);
        $this->assertSame('RuntimeException: Boom', $run['exception']);
    }

    public function test_a_task_missing_from_this_processs_schedule_fails_the_run()
    {
        resolve(ScheduleRepository::class)->queueRun('elsewhere', 'run-1', null);

        $this->assertSame(1, Artisan::call('horizon:run-scheduled-task', ['task' => 'elsewhere', 'run' => 'run-1']));

        $this->assertStringContainsString("This process's schedule has no such task", Artisan::output());

        $run = resolve(ScheduleRepository::class)->runs('elsewhere')['run-1'];
        $this->assertSame('failed', $run['status']);
        $this->assertStringContainsString("This process's schedule has no such task", $run['exception']);
    }

    public function test_a_command_task_runs_until_it_exits_even_when_scheduled_in_the_background()
    {
        $schedule = $this->app->make(Schedule::class);
        $fails = ScheduledTask::id($schedule->exec('exit 3'));
        $background = ScheduledTask::id($schedule->exec('true')->runInBackground());

        Artisan::call('horizon:run-scheduled-task', ['task' => $fails, 'run' => 'run-1']);
        Artisan::call('horizon:run-scheduled-task', ['task' => $background, 'run' => 'run-2']);

        $run = resolve(ScheduleRepository::class)->runs($fails)['run-1'];
        $this->assertSame('failed', $run['status']);
        $this->assertSame(3, $run['exit_code']);

        $run = resolve(ScheduleRepository::class)->runs($background)['run-2'];
        $this->assertSame('ran', $run['status']);
        $this->assertSame(0, $run['exit_code']);
    }

    public function test_a_task_that_may_not_overlap_is_skipped_while_it_runs_elsewhere()
    {
        $task = $this->app->make(Schedule::class)->call(fn () => static::$runs++)->name('counted')->withoutOverlapping();
        $id = ScheduledTask::id($task);

        $task->mutex->create($task);

        Artisan::call('horizon:run-scheduled-task', ['task' => $id, 'run' => 'run-1']);

        $this->assertSame(0, static::$runs);
        $this->assertSame('skipped', resolve(ScheduleRepository::class)->runs($id)['run-1']['status']);
        $this->assertSame('overlapping', resolve(ScheduleRepository::class)->runs($id)['run-1']['reason']);
    }

    public function test_run_now_marks_are_kept_apart_from_the_cron_slots()
    {
        $repository = resolve(ScheduleRepository::class);

        foreach (range(1, 31) as $index) {
            $this->travelTo(CarbonImmutable::createFromTimestamp($this->minute + $index));

            $repository->queueRun('task', 'run-'.$index, null);
            $repository->record('task', $this->minute + $index * 60, ['status' => 'ran', 'host' => 'a']);
        }

        $this->assertCount(30, $repository->marks('task'));
        $this->assertSame(array_map(fn ($index) => 'run-'.$index, range(2, 31)), array_keys($repository->runs('task')));
    }

    public function test_the_queued_job_starts_the_task_in_a_background_artisan_process()
    {
        $job = new RunScheduledTask('task', 'run-1');

        $this->assertSame(
            [PHP_BINARY, 'artisan', 'horizon:run-scheduled-task', 'task', 'run-1'],
            $job->command()
        );
    }
}
