<?php

namespace Laravel\Horizon\MasterSupervisorCommands;

use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Exec;
use Laravel\Horizon\MasterSupervisor;

class StopJob
{
    /**
     * The command executor.
     *
     * @var \Laravel\Horizon\Exec
     */
    public $exec;

    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * Create a new command instance.
     *
     * @param  \Laravel\Horizon\Exec  $exec
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @return void
     */
    public function __construct(Exec $exec, JobRepository $jobs)
    {
        $this->exec = $exec;
        $this->jobs = $jobs;
    }

    /**
     * Process the command.
     *
     * The process is only killed if it is one of this master's worker processes
     * and it is still running the job that was stopped.
     *
     * @param  \Laravel\Horizon\MasterSupervisor  $master
     * @param  array  $options
     * @return void
     */
    public function process(MasterSupervisor $master, array $options)
    {
        $pid = (int) ($options['pid'] ?? 0);

        if ($pid <= 1 || ($options['host'] ?? null) !== MasterSupervisor::basename() ||
            ! in_array($pid, $this->workerProcessIds($master), true) ||
            ! $this->isRunningJob($pid, (string) ($options['id'] ?? ''))) {
            return;
        }

        posix_kill($pid, SIGKILL);
    }

    /**
     * Get the process IDs of the worker processes of the master's supervisors.
     *
     * @param  \Laravel\Horizon\MasterSupervisor  $master
     * @return array
     */
    protected function workerProcessIds(MasterSupervisor $master)
    {
        return $master->supervisors
            ->map(fn ($supervisor) => (int) $supervisor->process->getPid())
            ->filter(fn ($pid) => $pid > 1)
            ->flatMap(fn ($pid) => $this->exec->run('pgrep -P '.$pid))
            ->map(fn ($pid) => (int) $pid)
            ->values()
            ->all();
    }

    /**
     * Determine if the given process is still running the given job.
     *
     * @param  int  $pid
     * @param  string  $id
     * @return bool
     */
    protected function isRunningJob($pid, $id)
    {
        $job = $this->jobs->getJobs([$id])->first();

        return $job && $job->status === 'reserved' && (int) $job->pid === $pid;
    }
}
