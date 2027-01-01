<?php

namespace Laravel\Horizon;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;

class ProcessInspector
{
    /**
     * The command executor.
     *
     * @var \Laravel\Horizon\Exec
     */
    public $exec;

    /**
     * Create a new process inspector instance.
     *
     * @param  \Laravel\Horizon\Exec  $exec
     * @return void
     */
    public function __construct(Exec $exec)
    {
        $this->exec = $exec;
    }

    /**
     * Get the IDs of all Horizon processes running on the system.
     *
     * @return array
     */
    public function current()
    {
        return array_diff(
            $this->exec->run('pgrep -f [h]orizon'),
            $this->exec->run('pgrep -f horizon:purge')
        );
    }

    /**
     * Get an array of running Horizon processes that can't be accounted for.
     *
     * @return array
     */
    public function orphaned()
    {
        return array_diff($this->current(), $this->monitoring());
    }

    /**
     * Get all of the process IDs Horizon is actively monitoring.
     *
     * @return array
     */
    public function monitoring()
    {
        return collect(app(SupervisorRepository::class)->all())
            ->pluck('pid')
            ->pipe(function ($processes) {
                $processes->each(function ($process) use (&$processes) {
                    $processes = $processes->merge($this->exec->run("pgrep -P {$process}"));
                });

                return $processes;
            })
            ->merge(Arr::pluck(app(MasterSupervisorRepository::class)->all(), 'pid'))
            ->all();
    }

    /**
     * Get the other master supervisors with the host name of this machine whose process is still there.
     *
     * @return \Illuminate\Support\Collection<int, \stdClass>
     */
    public function otherMasters()
    {
        $host = MasterSupervisor::basename();

        // In a container, this or another program can have the process ID of a master that crashed...
        $running = array_diff($this->current(), [getmypid()]);

        return collect(app(MasterSupervisorRepository::class)->all())
            ->filter(fn ($master) => Str::beforeLast($master->name, '-') === $host && in_array($master->pid, $running))
            ->values();
    }

    /**
     * Determine if there is no process with the given ID on this machine.
     *
     * @param  int  $pid
     * @return bool
     */
    public static function isGone($pid)
    {
        // Any other error, like a missing permission, means that the process does exist...
        return $pid > 1 && ! posix_kill($pid, 0) && posix_get_last_error() === PCNTL_ESRCH;
    }
}
