<?php

namespace Laravel\Horizon\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\ScheduledTask;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'horizon:run-scheduled-task')]
class RunScheduledTaskCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:run-scheduled-task
                            {task : The ID of the scheduled task}
                            {run : The ID of the requested run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Run a task of the schedule that was requested to run now';

    /**
     * Indicates whether the command should be shown in the Artisan command list.
     *
     * @var bool
     */
    protected $hidden = true;

    /**
     * Execute the console command.
     *
     * The task is found by its ID in this process's own schedule and runs in the foreground of this
     * process, even when it is scheduled to run in the background, so its outcome can be recorded.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @param  \Laravel\Horizon\Contracts\ScheduleRepository  $repository
     * @return int
     */
    public function handle(Schedule $schedule, ScheduleRepository $repository)
    {
        $id = $this->argument('task');
        $run = $this->argument('run');

        if (is_null($event = ScheduledTask::find($schedule, $id))) {
            $repository->updateRun($id, $run, $this->finished([
                'status' => 'failed',
                'exception' => "This process's schedule has no such task. Does it run the same release as the scheduler?",
            ]));

            $this->components->error("This process's schedule has no such task [{$id}].");

            return self::FAILURE;
        }

        $task = clone $event;

        $task->runInBackground = false;

        if ($task->withoutOverlapping && $task->mutex->exists($task)) {
            $repository->updateRun($id, $run, $this->finished(['status' => 'skipped', 'reason' => 'overlapping']));

            $this->components->warn('Skipping ['.ScheduledTask::name($task).'] because it is still running.');

            return self::SUCCESS;
        }

        $repository->updateRun($id, $run, [
            'status' => 'running',
            'started_at' => CarbonImmutable::now()->getTimestamp(),
            'host' => $this->host(),
        ]);

        $start = microtime(true);

        try {
            $task->run($this->laravel);

            $report = ['status' => (int) $task->exitCode === 0 ? 'ran' : 'failed', 'exit_code' => (int) $task->exitCode];
        } catch (Throwable $e) {
            report($e);

            $report = ['status' => 'failed', 'exit_code' => $task->exitCode, 'exception' => ScheduledTask::exception($e)];
        }

        $repository->updateRun($id, $run, $this->finished($report + [
            'duration' => $duration = round(microtime(true) - $start, 2),
        ]));

        ScheduledTask::measure($task, $report['status'] === 'ran', $duration);

        return $report['status'] === 'ran' ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Add the time and host of the end of the run to the given report.
     *
     * @param  array  $report
     * @return array
     */
    protected function finished(array $report)
    {
        return $report + ['finished_at' => CarbonImmutable::now()->getTimestamp(), 'host' => $this->host()];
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
}
