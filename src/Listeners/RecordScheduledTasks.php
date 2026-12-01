<?php

namespace Laravel\Horizon\Listeners;

use BackedEnum;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\ScheduledTask;
use Throwable;
use WeakMap;

class RecordScheduledTasks
{
    /**
     * The application instance.
     *
     * @var \Illuminate\Contracts\Foundation\Application
     */
    public $app;

    /**
     * The schedule repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\ScheduleRepository
     */
    public $schedule;

    /**
     * The tick this process is working through.
     *
     * @var string|null
     */
    protected $tick;

    /**
     * The minute this process is working through.
     *
     * @var int|null
     */
    protected $minute;

    /**
     * The tasks that already skip themselves while paused.
     *
     * @var \WeakMap
     */
    protected $guarded;

    /**
     * Create a new listener instance.
     *
     * @param  \Illuminate\Contracts\Foundation\Application  $app
     * @param  \Laravel\Horizon\Contracts\ScheduleRepository  $schedule
     * @return void
     */
    public function __construct(Application $app, ScheduleRepository $schedule)
    {
        $this->app = $app;
        $this->schedule = $schedule;
        $this->guarded = new WeakMap;
    }

    /**
     * Register the tasks of the schedule when a scheduler starts a tick and make each skip itself while paused.
     *
     * @param  \Illuminate\Console\Events\CommandStarting  $event
     * @return void
     */
    public function tickStarting(CommandStarting $event)
    {
        if ($event->command !== 'schedule:run' || ! $this->enabled()) {
            return;
        }

        $this->minute = CarbonImmutable::now()->startOfMinute()->getTimestamp();

        $tasks = $this->app->make(Schedule::class)->events();

        foreach ($tasks as $task) {
            $this->skipWhilePaused($task);
        }

        $this->attempt(function () use ($tasks) {
            $this->tick = $this->schedule->startTick($this->host(), $this->app->environment(), $this->minute);

            $this->schedule->register(array_map(ScheduledTask::describe(...), $tasks), $this->host(), $this->minute);

            $this->recordMaintenanceSkips($tasks);
        });
    }

    /**
     * Record that the scheduler finished its tick.
     *
     * @param  \Illuminate\Console\Events\CommandFinished  $event
     * @return void
     */
    public function tickFinished(CommandFinished $event)
    {
        if ($event->command !== 'schedule:run' || is_null($this->tick)) {
            return;
        }

        $this->attempt(fn () => $this->schedule->finishTick($this->tick));

        $this->tick = null;
    }

    /**
     * Record that a task started.
     *
     * @param  \Illuminate\Console\Events\ScheduledTaskStarting  $event
     * @return void
     */
    public function starting(ScheduledTaskStarting $event)
    {
        $this->report($event->task, [
            'status' => 'running',
            'started_at' => CarbonImmutable::now()->getTimestamp(),
        ], 1);
    }

    /**
     * Record that a task finished, unless it runs in the background and is yet to report back.
     *
     * @param  \Illuminate\Console\Events\ScheduledTaskFinished  $event
     * @return void
     */
    public function finished(ScheduledTaskFinished $event)
    {
        if ($event->task->runInBackground) {
            return;
        }

        $this->report($event->task, [
            'status' => (int) $event->task->exitCode === 0 ? 'ran' : 'failed',
            'duration' => round($event->runtime, 2),
            'exit_code' => $event->task->exitCode,
            'finished_at' => CarbonImmutable::now()->getTimestamp(),
        ]);

        if ((int) $event->task->exitCode === 0) {
            $this->measure($event->task, true, $event->runtime);
        }
    }

    /**
     * Record that a task failed.
     *
     * @param  \Illuminate\Console\Events\ScheduledTaskFailed  $event
     * @return void
     */
    public function failed(ScheduledTaskFailed $event)
    {
        $this->report($event->task, [
            'status' => 'failed',
            'duration' => is_null($runtime = $event->runtime ?? null) ? null : round($runtime, 2),
            'exit_code' => $event->task->exitCode,
            'exception' => ScheduledTask::exception($event->exception),
            'finished_at' => CarbonImmutable::now()->getTimestamp(),
        ]);

        $this->measure($event->task, false);
    }

    /**
     * Record that a task was skipped.
     *
     * @param  \Illuminate\Console\Events\ScheduledTaskSkipped  $event
     * @return void
     */
    public function skipped(ScheduledTaskSkipped $event)
    {
        $reason = $event->reason ?? null;

        $reason = $reason instanceof BackedEnum ? $reason->value : $reason;

        $this->report($event->task, [
            'status' => $reason === 'paused' ? 'paused' : 'skipped',
            'reason' => is_string($reason) ? $reason : null,
        ]);
    }

    /**
     * Record that a task that ran in the background reported back.
     *
     * @param  \Illuminate\Console\Events\ScheduledBackgroundTaskFinished  $event
     * @return void
     */
    public function backgroundFinished(ScheduledBackgroundTaskFinished $event)
    {
        if (! $this->enabled()) {
            return;
        }

        $this->attempt(function () use ($event) {
            $id = ScheduledTask::id($event->task);

            if (is_null($running = $this->schedule->running($id, $this->host()))) {
                return;
            }

            [$minute, $mark] = $running;

            $now = CarbonImmutable::now()->getTimestamp();

            $this->schedule->record($id, $minute, [
                'status' => (int) $event->task->exitCode === 0 ? 'ran' : 'failed',
                'duration' => $duration = max($now - ($mark['started_at'] ?? $minute), 0),
                'exit_code' => $event->task->exitCode,
                'finished_at' => $now,
                'host' => $this->host(),
            ]);

            ScheduledTask::measure($event->task, (int) $event->task->exitCode === 0, $duration);
        });
    }

    /**
     * Make the given task skip itself, and record the slot as paused, while it is paused.
     *
     * This costs one Redis read per due task. When Redis cannot be reached, the task runs.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $task
     * @return void
     */
    protected function skipWhilePaused(Event $task)
    {
        if (isset($this->guarded[$task])) {
            return;
        }

        $this->guarded[$task] = true;

        $id = ScheduledTask::id($task);

        $task->skip(function () use ($task, $id) {
            try {
                if (! $this->schedule->isPaused($id)) {
                    return false;
                }
            } catch (Throwable $e) {
                report($e);

                return false;
            }

            $this->report($task, ['status' => 'paused']);

            return true;
        });
    }

    /**
     * Record the due tasks the scheduler leaves out while the application is down for maintenance.
     *
     * @param  array  $tasks
     * @return void
     */
    protected function recordMaintenanceSkips(array $tasks)
    {
        if (! $this->app->isDownForMaintenance()) {
            return;
        }

        foreach ($tasks as $task) {
            if ($task->runsInMaintenanceMode() || ! $task->runsInEnvironment($this->app->environment())) {
                continue;
            }

            $now = CarbonImmutable::now()->setTimezone(ScheduledTask::timezone($task));

            if ((new CronExpression($task->expression))->isDue($now->toDateTimeString())) {
                $this->report($task, ['status' => 'skipped', 'reason' => 'maintenance']);
            }
        }
    }

    /**
     * Merge the given report into the task's mark for the current minute.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $task
     * @param  array  $report
     * @param  int  $runs
     * @return void
     */
    protected function report($task, array $report, $runs = 0)
    {
        if (! $this->enabled()) {
            return;
        }

        $this->attempt(fn () => $this->schedule->record(
            ScheduledTask::id($task), $this->minute(), $report + ['host' => $this->host()], $runs
        ));
    }

    /**
     * Count a run of the given task in its metrics.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $task
     * @param  bool  $succeeded
     * @param  float|null  $seconds
     * @return void
     */
    protected function measure($task, $succeeded, $seconds = null)
    {
        if ($this->enabled()) {
            $this->attempt(fn () => ScheduledTask::measure($task, $succeeded, $seconds));
        }
    }

    /**
     * Get the minute the scheduler is working through.
     *
     * @return int
     */
    protected function minute()
    {
        return $this->minute ?? CarbonImmutable::now()->startOfMinute()->getTimestamp();
    }

    /**
     * Get the name of this host.
     *
     * @return string
     */
    protected function host()
    {
        return gethostname() ?: 'unknown';
    }

    /**
     * Determine if scheduled tasks are recorded.
     *
     * @return bool
     */
    protected function enabled()
    {
        return (bool) config('horizon.schedule.enabled', true);
    }

    /**
     * Run the given callback, reporting instead of throwing any failure so the scheduler carries on.
     *
     * @param  callable  $callback
     * @return void
     */
    protected function attempt(callable $callback)
    {
        try {
            $callback();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
