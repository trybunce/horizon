<?php

namespace Laravel\Horizon\Listeners;

use BackedEnum;
use Illuminate\Queue\Events\WorkerStopping;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\Events\WorkerProcessRestarting;
use Laravel\Horizon\RestartReasons;

class RecordWorkerRestart
{
    /**
     * The insights repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\InsightsRepository
     */
    public $insights;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Contracts\InsightsRepository  $insights
     * @return void
     */
    public function __construct(InsightsRepository $insights)
    {
        $this->insights = $insights;
    }

    /**
     * Record why a worker process that exited on its own is being replaced.
     *
     * Only the workers of a pool are restarted. Workers stopped by scaling down, by restarting the
     * pool or by terminating the supervisor are not, so they never get here. Workers that report
     * being interrupted or told to restart stopped on purpose and are not recorded either.
     *
     * @param  \Laravel\Horizon\Events\WorkerProcessRestarting  $event
     * @return void
     */
    public function handle(WorkerProcessRestarting $event)
    {
        $process = $event->process;

        if (! $this->enabled() || is_null($options = $process->supervisorOptions)) {
            return;
        }

        $report = $process->pid ? $this->insights->pullWorkerStop($process->pid) : null;

        if (is_null($reason = RestartReasons::classify($process->process->getExitCode(), $report))) {
            return;
        }

        $this->insights->recordRestart(
            $options->name, $options->queue, $reason, $report['memory'] ?? null, $report['jobs'] ?? null
        );
    }

    /**
     * Report why a Horizon worker is stopping, for its supervisor to read once it exits.
     *
     * Laravel reports the reason since 12.59, and the memory and jobs processed since 13.18.
     *
     * @param  \Illuminate\Queue\Events\WorkerStopping  $event
     * @return void
     */
    public function stopping(WorkerStopping $event)
    {
        if (! $this->enabled() || ! app()->runningConsoleCommand('horizon:work')) {
            return;
        }

        $reason = property_exists($event, 'reason') ? $event->reason : null;
        $memory = property_exists($event, 'memoryUsage') ? $event->memoryUsage : null;
        $jobs = property_exists($event, 'jobsProcessed') ? $event->jobsProcessed : null;

        $this->insights->reportWorkerStop((int) getmypid(), [
            'status' => (int) $event->status,
            'reason' => $reason instanceof BackedEnum ? (string) $reason->value : null,
            'memory' => is_numeric($memory) ? (int) round($memory * 1024 * 1024) : null,
            'jobs' => is_numeric($jobs) ? (int) $jobs : null,
        ]);
    }

    /**
     * Determine if insights are enabled.
     *
     * @return bool
     */
    protected function enabled()
    {
        return (bool) config('horizon.insights.enabled', false);
    }
}
