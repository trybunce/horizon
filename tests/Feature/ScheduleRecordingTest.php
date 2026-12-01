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
use Illuminate\Console\Scheduling\ScheduledTaskSkipReason;
use Illuminate\Support\Facades\Artisan;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\ScheduledTask;
use Laravel\Horizon\Tests\IntegrationTest;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class ScheduleRecordingTest extends IntegrationTest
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

        $this->travelToSecond($this->minute);
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('cache.default', 'array');
    }

    public function test_a_tick_registers_each_task_it_considers_with_its_flags_and_host()
    {
        $schedule = $this->app->make(Schedule::class);

        $schedule->command('inspire')->hourly()->withoutOverlapping()->onOneServer()->runInBackground()->evenInMaintenanceMode();
        $schedule->call(fn () => null)->name('prune')->everyFiveMinutes()->environments(['production'])->timezone('Africa/Lagos');
        $schedule->exec('ls -la')->daily();
        $schedule->job(Jobs\BasicJob::class)->everyMinute();
        $schedule->call(fn () => null)->everyTenSeconds();

        $this->startTick();

        $tasks = collect(resolve(ScheduleRepository::class)->tasks())->keyBy('type');

        $this->assertCount(5, resolve(ScheduleRepository::class)->tasks());
        $this->assertSame(['closure', 'command', 'job', 'shell'], $tasks->keys()->sort()->values()->all());

        $command = $tasks['command'];
        $this->assertSame('php artisan inspire', $command['name']);
        $this->assertSame('0 * * * *', $command['expression']);
        $this->assertSame('UTC', $command['timezone']);
        $this->assertSame([
            'without_overlapping' => true,
            'on_one_server' => true,
            'run_in_background' => true,
            'even_in_maintenance_mode' => true,
            'environments' => [],
        ], $command['flags']);
        $this->assertSame(gethostname(), $command['host']);
        $this->assertSame($this->minute, $command['last_seen']);

        $this->assertSame('ls -la', $tasks['shell']['name']);
        $this->assertSame(Jobs\BasicJob::class, $tasks['job']['name']);

        $closures = collect(resolve(ScheduleRepository::class)->tasks())->where('type', 'closure')->keyBy('name');
        $this->assertSame(['production'], $closures['prune']['flags']['environments']);
        $this->assertSame('Africa/Lagos', $closures['prune']['timezone']);
        $this->assertStringStartsWith('Closure at ', $unnamed = $closures->keys()->first(fn ($name) => $name !== 'prune'));
        $this->assertSame(10, $closures[$unnamed]['repeat_seconds']);

        $this->assertSame([['host' => gethostname(), 'environment' => 'testing', 'last_tick' => $this->minute]], resolve(ScheduleRepository::class)->hosts());
    }

    public function test_the_task_id_is_the_same_on_every_scheduler_and_changes_with_the_timing()
    {
        $first = new Schedule('UTC');
        $second = new Schedule('UTC');

        $this->assertSame(
            ScheduledTask::id($first->command('inspire')->hourly()),
            ScheduledTask::id($second->command('inspire')->hourly())
        );

        $this->assertSame(
            ScheduledTask::id($first->call(fn () => 1)->name('prune')),
            ScheduledTask::id($second->call(fn () => 2)->name('prune'))
        );

        $id = ScheduledTask::id($first->command('inspire')->hourly());

        $this->assertNotSame($id, ScheduledTask::id($second->command('inspire')->daily()));
        $this->assertNotSame($id, ScheduledTask::id((new Schedule('Africa/Lagos'))->command('inspire')->hourly()));
        $this->assertNotSame($id, ScheduledTask::id($second->command('inspire --quiet')->hourly()));
    }

    public function test_each_due_task_gets_one_mark_for_the_minute_with_its_outcome()
    {
        $schedule = $this->app->make(Schedule::class);

        $works = $schedule->call(fn () => null)->name('works')->everyMinute();
        $breaks = $schedule->call(fn () => throw new RuntimeException('Boom'))->name('breaks')->everyMinute();
        $never = $schedule->call(fn () => null)->name('never')->everyMinute()->when(false);
        $later = $schedule->call(fn () => null)->name('later')->hourlyAt(30);

        $this->travelToSecond($this->minute + 1);

        $this->tick();

        $mark = $this->marks($works)[$this->minute];
        $this->assertSame('ran', $mark['status']);
        $this->assertSame(1, $mark['count']);
        $this->assertSame(0, $mark['exit_code']);
        $this->assertSame(gethostname(), $mark['host']);
        $this->assertIsNumeric($mark['duration']);

        $mark = $this->marks($breaks)[$this->minute];
        $this->assertSame('failed', $mark['status']);
        $this->assertSame('RuntimeException: Boom', $mark['exception']);
        $this->assertSame(1, $mark['exit_code']);

        $mark = $this->marks($never)[$this->minute];
        $this->assertSame('skipped', $mark['status']);
        $this->assertSame(0, $mark['count']);

        if (enum_exists(ScheduledTaskSkipReason::class)) {
            $this->assertSame('condition_not_met', $mark['reason']);
        }

        $this->assertSame([], $this->marks($later));
    }

    public function test_a_run_beats_a_skip_when_several_schedulers_report_the_same_minute()
    {
        $repository = resolve(ScheduleRepository::class);

        $repository->record('first', $this->minute, ['status' => 'skipped', 'reason' => 'ran_on_another_server', 'host' => 'b']);
        $repository->record('first', $this->minute, ['status' => 'running', 'started_at' => $this->minute, 'host' => 'a'], 1);
        $repository->record('first', $this->minute, ['status' => 'skipped', 'reason' => 'ran_on_another_server', 'host' => 'c']);
        $repository->record('first', $this->minute, ['status' => 'ran', 'duration' => 2.5, 'exit_code' => 0, 'host' => 'a']);

        $this->assertSame(
            ['status' => 'ran', 'started_at' => $this->minute, 'host' => 'a', 'count' => 1, 'duration' => 2.5, 'exit_code' => 0],
            $this->sorted($repository->marks('first')[$this->minute], ['status', 'started_at', 'host', 'count', 'duration', 'exit_code'])
        );

        $repository->record('second', $this->minute, ['status' => 'paused', 'host' => 'a']);
        $repository->record('second', $this->minute, ['status' => 'skipped', 'reason' => 'condition_not_met', 'host' => 'b']);

        $this->assertSame('paused', $repository->marks('second')[$this->minute]['status']);
        $this->assertArrayNotHasKey('reason', $repository->marks('second')[$this->minute]);
    }

    public function test_sub_minute_runs_share_one_mark_with_their_count_and_longest_duration()
    {
        $task = $this->app->make(Schedule::class)->call(fn () => null)->name('fast')->everyTenSeconds();

        foreach ([0.5, 2.25, 1.0] as $runtime) {
            event(new ScheduledTaskStarting($task));
            event(new ScheduledTaskFinished($task, $runtime));
        }

        $mark = $this->marks($task)[$this->minute];
        $this->assertSame('ran', $mark['status']);
        $this->assertSame(3, $mark['count']);
        $this->assertSame(2.25, $mark['duration']);

        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFailed($task, new Exception('Nope'), 0.25));
        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.5));

        $mark = $this->marks($task)[$this->minute];
        $this->assertSame('failed', $mark['status']);
        $this->assertSame('Exception: Nope', $mark['exception']);
        $this->assertSame(5, $mark['count']);
        $this->assertSame(2.25, $mark['duration']);
    }

    public function test_a_task_running_in_the_background_is_running_until_it_reports_back()
    {
        $task = $this->app->make(Schedule::class)->command('inspire')->everyMinute()->runInBackground();

        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.01));

        $this->assertSame('running', $this->marks($task)[$this->minute]['status']);

        $this->travelToSecond($this->minute + 90);
        $task->exitCode = 0;
        event(new ScheduledBackgroundTaskFinished($task));

        $mark = $this->marks($task)[$this->minute];
        $this->assertSame('ran', $mark['status']);
        $this->assertEquals(90, $mark['duration']);

        $this->travelToSecond($this->minute + 120);
        event(new ScheduledTaskStarting($task));

        $this->travelToSecond($this->minute + 125);
        $task->exitCode = 3;
        event(new ScheduledBackgroundTaskFinished($task));

        $mark = $this->marks($task)[$this->minute + 120];
        $this->assertSame('failed', $mark['status']);
        $this->assertSame(3, $mark['exit_code']);
        $this->assertSame('ran', $this->marks($task)[$this->minute]['status']);
    }

    public function test_only_the_newest_30_slots_of_a_task_are_kept()
    {
        $repository = resolve(ScheduleRepository::class);

        foreach (range(0, 34) as $slot) {
            $repository->record('task', $this->minute + $slot * 60, ['status' => 'ran', 'host' => 'a']);
        }

        $minutes = array_keys($repository->marks('task'));

        $this->assertCount(30, $minutes);
        $this->assertSame($this->minute + 5 * 60, $minutes[0]);
        $this->assertSame($this->minute + 34 * 60, $minutes[29]);
    }

    public function test_a_task_no_scheduler_reported_for_an_hour_is_dropped_while_others_are_reported()
    {
        $repository = resolve(ScheduleRepository::class);
        $schedule = new Schedule('UTC');

        $kept = ScheduledTask::describe($schedule->command('inspire')->everyMinute());
        $removed = ScheduledTask::describe($schedule->command('about')->everyMinute());

        $repository->register([$kept, $removed], 'a', $this->minute);
        $repository->record($removed['id'], $this->minute, ['status' => 'ran', 'host' => 'a']);

        $this->travelToSecond($this->minute + 3600);
        $repository->register([$kept], 'a', $this->minute + 3600);

        $this->assertCount(2, $repository->tasks());

        $this->travelToSecond($this->minute + 3660);
        $repository->register([], 'a', $this->minute + 3660);

        $this->assertCount(2, $repository->tasks());

        $repository->register([$kept], 'a', $this->minute + 3660);

        $this->assertSame([$kept['id']], array_column($repository->tasks(), 'id'));
        $this->assertSame([], $repository->marks($removed['id']));

        $this->travelToSecond($this->minute + 3 * 3600);

        $this->assertSame([$kept['id']], array_column($repository->tasks(), 'id'));
    }

    public function test_a_run_that_started_over_a_day_ago_and_never_finished_has_no_end()
    {
        $repository = resolve(ScheduleRepository::class);

        $repository->record('task', $this->minute, ['status' => 'running', 'started_at' => $this->minute, 'host' => 'a'], 1);

        $this->travelToSecond($this->minute + 86400);
        $this->assertSame('running', $repository->marks('task')[$this->minute]['status']);

        $this->travelToSecond($this->minute + 86401);
        $this->assertSame('no_end', $repository->marks('task')[$this->minute]['status']);

        $repository->record('task', $this->minute, ['status' => 'ran', 'host' => 'a']);
        $this->assertSame('ran', $repository->marks('task')[$this->minute]['status']);
    }

    public function test_a_finished_tick_no_longer_works_through_its_minute()
    {
        $this->startTick();

        $this->assertCount(1, resolve(ScheduleRepository::class)->connection()->hgetall('schedule:ticks'));

        event(new CommandFinished('schedule:run', new ArrayInput([]), new NullOutput, 0));

        $this->assertSame([], resolve(ScheduleRepository::class)->connection()->hgetall('schedule:ticks'));
    }

    /**
     * Travel to the given timestamp.
     *
     * @param  int  $timestamp
     * @return void
     */
    protected function travelToSecond($timestamp)
    {
        $this->travelTo(CarbonImmutable::createFromTimestamp($timestamp));
    }

    /**
     * Run a tick of the scheduler.
     *
     * @return void
     */
    protected function tick()
    {
        $this->startTick();

        Artisan::call('schedule:run');

        event(new CommandFinished('schedule:run', new ArrayInput([]), new NullOutput, 0));
    }

    /**
     * Signal that a tick of the scheduler starts, as the framework does outside of tests.
     *
     * @return void
     */
    protected function startTick()
    {
        event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
    }

    /**
     * Get the marks of the given task.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $task
     * @return array
     */
    protected function marks($task)
    {
        return resolve(ScheduleRepository::class)->marks(ScheduledTask::id($task));
    }

    /**
     * Get the given keys of the mark in the given order.
     *
     * @param  array  $mark
     * @param  array  $keys
     * @return array
     */
    protected function sorted(array $mark, array $keys)
    {
        $this->assertEqualsCanonicalizing($keys, array_keys($mark));

        return array_merge(array_flip($keys), $mark);
    }
}
