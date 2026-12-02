<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\Repositories\RedisScheduleRepository;
use Laravel\Horizon\ScheduledTask;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class ScheduleMissedAndPausedTest extends IntegrationTest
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

        $this->travelToSecond($this->minute);
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.maintenance', ['driver' => 'cache', 'store' => 'array']);
    }

    public function test_a_due_slot_nobody_ran_or_skipped_is_missed_once_it_is_a_minute_old()
    {
        $task = $this->app->make(Schedule::class)->command('inspire')->everyMinute();

        $this->register();

        $this->travelToSecond($this->minute + 59);
        resolve(ScheduleRepository::class)->detectMissed();
        $this->assertSame([], $this->marks($task));

        $this->travelToSecond($this->minute + 60);
        resolve(ScheduleRepository::class)->detectMissed();
        $this->assertSame([$this->minute => 'missed'], $this->statuses($task));
    }

    public function test_a_slot_is_not_missed_while_a_scheduler_still_works_through_its_minute()
    {
        $task = $this->app->make(Schedule::class)->command('inspire')->everyMinute();

        $this->startTick();

        $this->travelToSecond($this->minute + 150);
        resolve(ScheduleRepository::class)->detectMissed();
        $this->assertSame([$this->minute + 60 => 'missed'], $this->statuses($task));

        $this->finishTick();

        resolve(ScheduleRepository::class)->detectMissed();
        $this->assertSame([$this->minute => 'missed', $this->minute + 60 => 'missed'], $this->statuses($task));
    }

    public function test_reported_slots_are_not_missed_and_a_late_report_replaces_a_missed_slot()
    {
        $task = $this->app->make(Schedule::class)->command('inspire')->everyFiveMinutes();
        $id = ScheduledTask::id($task);

        $this->register();
        resolve(ScheduleRepository::class)->record($id, $this->minute, ['status' => 'skipped', 'host' => 'a']);

        $this->travelToSecond($this->minute + 600);
        resolve(ScheduleRepository::class)->detectMissed();
        $this->assertSame([$this->minute => 'skipped', $this->minute + 300 => 'missed'], $this->statuses($task));

        resolve(ScheduleRepository::class)->record($id, $this->minute + 300, ['status' => 'ran', 'host' => 'a']);
        resolve(ScheduleRepository::class)->detectMissed();
        $this->assertSame([$this->minute => 'skipped', $this->minute + 300 => 'ran'], $this->statuses($task));
    }

    public function test_slots_before_a_task_was_first_seen_or_after_it_left_the_schedule_are_not_missed()
    {
        $schedule = new Schedule('UTC');
        $kept = $schedule->command('inspire')->everyMinute();
        $removed = $schedule->command('about')->everyMinute();

        $this->travelToSecond($this->minute + 120);
        $this->register([$kept, $removed]);

        $this->travelToSecond($this->minute + 240);
        $this->register([$kept]);

        $this->travelToSecond($this->minute + 360);
        resolve(ScheduleRepository::class)->detectMissed();

        $this->assertSame([$this->minute + 120, $this->minute + 180, $this->minute + 240, $this->minute + 300], array_keys($this->marks($kept)));
        $this->assertSame([$this->minute + 120 => 'missed'], $this->statuses($removed));
    }

    public function test_a_task_limited_to_an_environment_no_reporting_scheduler_runs_is_never_missed()
    {
        $schedule = $this->app->make(Schedule::class);
        $elsewhere = $schedule->command('inspire')->everyMinute()->environments(['production']);
        $here = $schedule->command('about')->everyMinute()->environments(['production', 'testing']);

        $this->startTick();
        $this->finishTick();

        $this->travelToSecond($this->minute + 120);
        resolve(ScheduleRepository::class)->detectMissed();

        $this->assertSame([], $this->marks($elsewhere));
        $this->assertSame([$this->minute => 'missed', $this->minute + 60 => 'missed'], $this->statuses($here));
    }

    public function test_due_tasks_skipped_for_maintenance_are_not_missed()
    {
        $schedule = $this->app->make(Schedule::class);
        $skipped = $schedule->call(fn () => static::$runs++)->name('counted')->everyMinute();
        $runs = $schedule->call(fn () => null)->name('runs')->everyMinute()->evenInMaintenanceMode();
        $later = $schedule->call(fn () => null)->name('later')->hourlyAt(30);

        $this->app->maintenanceMode()->activate([]);

        $this->tick();

        $this->assertSame(0, static::$runs);
        $this->assertSame('skipped', $this->marks($skipped)[$this->minute]['status']);
        $this->assertSame('maintenance', $this->marks($skipped)[$this->minute]['reason']);
        $this->assertSame('ran', $this->marks($runs)[$this->minute]['status']);
        $this->assertSame([], $this->marks($later));
    }

    public function test_the_scheduler_is_stalled_when_no_scheduler_started_a_tick_for_two_minutes()
    {
        $this->assertTrue(resolve(ScheduleRepository::class)->stalled());

        $this->startTick();

        $this->travelToSecond($this->minute + 120);
        $this->assertFalse(resolve(ScheduleRepository::class)->stalled());
        $this->assertSame(['host' => gethostname(), 'at' => $this->minute], resolve(ScheduleRepository::class)->lastTick());

        $this->travelToSecond($this->minute + 121);
        $this->assertTrue(resolve(ScheduleRepository::class)->stalled());
    }

    public function test_every_scheduler_skips_a_paused_task_until_it_is_resumed_without_making_up_its_slots()
    {
        $task = $this->app->make(Schedule::class)->call(fn () => static::$runs++)->name('counted')->everyMinute();
        $id = ScheduledTask::id($task);

        resolve(ScheduleRepository::class)->pause($id);
        $this->assertSame([$id], resolve(ScheduleRepository::class)->paused());

        $this->tick();
        $this->travelToSecond($this->minute + 60);
        $this->tick();

        $this->assertSame(0, static::$runs);
        $this->assertSame([$this->minute => 'paused', $this->minute + 60 => 'paused'], $this->statuses($task));

        $this->travelToSecond($this->minute + 300);
        resolve(ScheduleRepository::class)->detectMissed();
        $this->assertSame([$this->minute => 'paused', $this->minute + 60 => 'paused'], $this->statuses($task));

        resolve(ScheduleRepository::class)->resume($id);
        $this->assertSame([], resolve(ScheduleRepository::class)->paused());

        $this->tick();

        $this->assertSame(1, static::$runs);
        $this->assertSame('ran', $this->marks($task)[$this->minute + 300]['status']);
        $this->assertArrayNotHasKey($this->minute + 120, $this->marks($task));
    }

    public function test_a_paused_task_runs_when_redis_cannot_be_reached()
    {
        $repository = Mockery::mock(RedisScheduleRepository::class.'[isPaused]', [$this->app['redis']]);
        $repository->shouldReceive('isPaused')->andThrow(new RuntimeException('Connection refused'));
        $this->app->instance(ScheduleRepository::class, $repository);

        $this->app->make(Schedule::class)->call(fn () => static::$runs++)->name('counted')->everyMinute();

        $this->tick();

        $this->assertSame(1, static::$runs);
    }

    /**
     * Register the given tasks, or those of the application's schedule, as a scheduler does on a tick.
     *
     * @param  array|null  $events
     * @return void
     */
    protected function register(?array $events = null)
    {
        $events ??= $this->app->make(Schedule::class)->events();

        resolve(ScheduleRepository::class)->register(
            array_map(ScheduledTask::describe(...), $events), 'a', CarbonImmutable::now()->startOfMinute()->getTimestamp()
        );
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

        $this->finishTick();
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
     * Signal that a tick of the scheduler finished, as the framework does outside of tests.
     *
     * @return void
     */
    protected function finishTick()
    {
        event(new CommandFinished('schedule:run', new ArrayInput([]), new NullOutput, 0));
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
     * Get the status of each mark of the given task.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $task
     * @return array
     */
    protected function statuses($task)
    {
        return array_map(fn ($mark) => $mark['status'], $this->marks($task));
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
}
