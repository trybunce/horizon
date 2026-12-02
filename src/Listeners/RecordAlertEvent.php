<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Support\Str;
use Laravel\Horizon\Alerts\AlertEvents;
use Laravel\Horizon\Alerts\AlertManager;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events\JobsMigrated;
use Laravel\Horizon\Events\MasterSupervisorOutOfMemory;
use Laravel\Horizon\Events\SupervisorOutOfMemory;
use Laravel\Horizon\Events\UnableToLaunchProcess;

class RecordAlertEvent
{
    /**
     * The alert events instance.
     *
     * @var \Laravel\Horizon\Alerts\AlertEvents
     */
    public $events;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Alerts\AlertEvents  $events
     * @return void
     */
    public function __construct(AlertEvents $events)
    {
        $this->events = $events;
    }

    /**
     * Record a supervisor that ran out of memory, before it terminates.
     *
     * @param  \Laravel\Horizon\Events\SupervisorOutOfMemory  $event
     * @return void
     */
    public function supervisorOutOfMemory(SupervisorOutOfMemory $event)
    {
        rescue(fn () => $this->events->record('supervisor_out_of_memory', [
            'supervisor' => $event->supervisor->name,
            'memory' => (int) round($event->getMemoryUsage()),
            'limit' => $this->limit($event->supervisor->options->memory),
        ]));
    }

    /**
     * Record a master supervisor that ran out of memory, before it terminates.
     *
     * @param  \Laravel\Horizon\Events\MasterSupervisorOutOfMemory  $event
     * @return void
     */
    public function masterOutOfMemory(MasterSupervisorOutOfMemory $event)
    {
        rescue(fn () => $this->events->record('master_out_of_memory', [
            'master' => $event->master->name,
            'memory' => (int) ceil($event->master->memoryUsage()),
            'limit' => $this->limit(config('horizon.memory_limit', 64)),
        ]));
    }

    /**
     * Record a worker process that could not be launched.
     *
     * @param  \Laravel\Horizon\Events\UnableToLaunchProcess  $event
     * @return void
     */
    public function processLaunchFailed(UnableToLaunchProcess $event)
    {
        if (is_null($options = $event->process->supervisorOptions)) {
            return;
        }

        rescue(fn () => $this->events->record('process_launch_failed', [
            'supervisor' => $options->name,
            'connection' => $options->connection,
            'queue' => $options->queue,
        ]));
    }

    /**
     * Record reserved jobs that were put back on their queue because "retry_after" ran out.
     *
     * Jobs stopped from the dashboard are put back the same way, so they are left out.
     *
     * @param  \Laravel\Horizon\Events\JobsMigrated  $event
     * @return void
     */
    public function reservationsExpired(JobsMigrated $event)
    {
        if (! AlertManager::enabled() || ! Str::endsWith((string) $event->from, ':reserved')) {
            return;
        }

        $jobs = app(JobRepository::class);

        foreach ($event->payloads as $payload) {
            if (method_exists($jobs, 'wasStopped') && $jobs->wasStopped($payload->id())) {
                continue;
            }

            $timeout = $payload->decoded['timeout'] ?? null;

            rescue(fn () => $this->events->record('reservation_expired', [
                'connection' => $event->connectionName,
                'queue' => $event->queue,
                'job' => $payload->displayName(),
                'job_id' => $payload->id(),
                'timeout' => is_numeric($timeout) ? (int) $timeout : null,
            ]));
        }
    }

    /**
     * Get a memory limit as text, where a plain number is in megabytes.
     *
     * @param  mixed  $limit
     * @return string
     */
    protected function limit($limit)
    {
        return is_numeric($limit) ? $limit.'MB' : (string) $limit;
    }
}
