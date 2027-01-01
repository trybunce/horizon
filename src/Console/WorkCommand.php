<?php

namespace Laravel\Horizon\Console;

use Illuminate\Queue\Console\WorkCommand as BaseWorkCommand;
use Laravel\Horizon\ProcessInspector;
use Laravel\Horizon\QueueCommandString;
use Laravel\Horizon\WeightedQueueOrder;
use Laravel\Horizon\Worker;

class WorkCommand extends BaseWorkCommand
{
    /**
     * The console command name.
     *
     * @var string
     */
    protected $signature = 'horizon:work
                            {connection? : The name of the queue connection to work}
                            {--name=default : The name of the worker}
                            {--delay=0 : The number of seconds to delay failed jobs (Deprecated)}
                            {--backoff=0 : The number of seconds to wait before retrying a job that encountered an uncaught exception}
                            {--max-jobs=0 : The number of jobs to process before stopping}
                            {--max-time=0 : The maximum number of seconds the worker should run}
                            {--daemon : Run the worker in daemon mode (Deprecated)}
                            {--force : Force the worker to run even in maintenance mode}
                            {--memory=128 : The memory limit in megabytes}
                            {--once : Only process the next job on the queue}
                            {--stop-when-empty : Stop when the queue is empty}
                            {--stop-when-empty-for=0 : Stop when no jobs have been processed for the given number of seconds}
                            {--queue= : The names of the queues to work}
                            {--sleep=3 : Number of seconds to sleep when no job is available}
                            {--rest=0 : Number of seconds to rest between jobs}
                            {--supervisor= : The name of the supervisor the worker belongs to}
                            {--timeout=60 : The number of seconds a child process can run}
                            {--tries=0 : Number of times to attempt a job before logging it failed}
                            {--json : Output the queue worker information as JSON}
                            {--weights= : The weight of each queue, such as "high:3,default:1"}';

    /**
     * Indicates whether the command should be shown in the Artisan command list.
     *
     * @var bool
     */
    protected $hidden = true;

    /**
     * Execute the console command.
     *
     * @return void
     */
    public function handle()
    {
        // Nobody reads the output once the supervisor is gone, and PHP would then end a job in the middle when it prints...
        if (config('horizon.fast_termination') || $this->option('supervisor')) {
            ignore_user_abort(true);
        }

        if ($this->worker instanceof Worker) {
            $this->worker->setQueueWeights(
                QueueCommandString::parseWeights($this->option('weights')),
                $this->laravel->make(WeightedQueueOrder::class)
            );

            if ($this->option('supervisor') && function_exists('posix_getppid')) {
                $this->worker->setSupervisor($this->option('supervisor'), $this->supervisorPid());
            }
        }

        parent::handle();
    }

    /**
     * Get the process ID of the supervisor that started the worker.
     *
     * @return int
     */
    protected function supervisorPid()
    {
        $parent = posix_getppid();
        $supervisor = (int) getenv('HORIZON_SUPERVISOR_PID');

        // If the supervisor was killed while this worker was booting, the parent is another process by now. Otherwise
        // the parent counts, because a custom command can put a shell between the supervisor and its worker...
        return ProcessInspector::isGone($supervisor) ? $supervisor : $parent;
    }
}
