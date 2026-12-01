<?php

namespace Laravel\Horizon\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Laravel\Horizon\BackgroundProcess;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\ScheduledTask;
use Throwable;

class RunScheduledTask implements ShouldQueue
{
    use Queueable;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * Create a new job instance.
     *
     * @param  string  $task  The ID of the scheduled task.
     * @param  string  $run  The ID of the requested run.
     * @return void
     */
    public function __construct(
        public $task,
        public $run,
    ) {
    }

    /**
     * Execute the job.
     *
     * The task never runs inside the worker: a background Artisan process finds it by ID in its
     * own schedule and runs it, so a long or crashing task cannot hold up or take down the worker.
     *
     * @param  \Laravel\Horizon\Contracts\ScheduleRepository  $schedule
     * @return void
     *
     * @throws \Throwable
     */
    public function handle(ScheduleRepository $schedule)
    {
        try {
            (new BackgroundProcess($this->command(), base_path()))
                ->setTimeout(null)
                ->disableOutput()
                ->start();
        } catch (Throwable $e) {
            $schedule->updateRun($this->task, $this->run, [
                'status' => 'failed',
                'exception' => ScheduledTask::exception($e),
                'finished_at' => CarbonImmutable::now()->getTimestamp(),
            ]);

            throw $e;
        }
    }

    /**
     * Get the arguments of the process that runs the task.
     *
     * @return array
     */
    public function command()
    {
        return [
            PHP_BINARY,
            defined('ARTISAN_BINARY') ? ARTISAN_BINARY : 'artisan',
            'horizon:run-scheduled-task',
            $this->task,
            $this->run,
        ];
    }
}
