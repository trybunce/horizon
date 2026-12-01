<?php

namespace Laravel\Horizon\Mcp\Tools;

use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class QueueOverview extends Tool
{
    /**
     * The description of the tool.
     *
     * @var string
     */
    protected string $description = 'Get whether Horizon is running, the jobs processed per minute, the recent and recently failed job counts, and for each queue its backlog, delayed and failed jobs, actual and expected wait, time to clear (seconds), worker processes and whether it is paused.';

    /**
     * Handle the tool request.
     *
     * @param  \Laravel\Mcp\Request  $request
     * @return \Laravel\Mcp\Response
     */
    public function handle(Request $request)
    {
        $jobs = app(JobRepository::class);

        $queues = collect(app(WorkloadRepository::class)->get())
            ->sortBy('name')
            ->map(fn ($queue) => [
                'connection' => $queue['connection'],
                ...$this->queue($queue),
                'processes' => $queue['processes'],
                'split_queues' => is_null($queue['split_queues'])
                    ? null
                    : collect($queue['split_queues'])->map(fn ($queue) => $this->queue($queue))->values()->all(),
            ])
            ->values();

        return $this->json([
            'status' => $this->status(),
            'jobs_per_minute' => app(MetricsRepository::class)->jobsProcessedPerMinute(),
            'recent_jobs' => $jobs->countRecent(),
            'failed_jobs' => $jobs->countRecentlyFailed(),
            'periods' => [
                'recent_jobs_minutes' => (int) config('horizon.trim.recent', 60),
                'failed_jobs_minutes' => (int) config('horizon.trim.recent_failed', config('horizon.trim.failed', 10080)),
            ],
            'processes' => $queues->sum('processes'),
            'queues' => $queues->all(),
        ]);
    }

    /**
     * Get the workload figures of the given queue.
     *
     * @param  array  $queue
     * @return array
     */
    protected function queue(array $queue)
    {
        return [
            'name' => $queue['name'],
            'backlog' => $queue['length'],
            'delayed' => $queue['delayed'],
            'failed' => $queue['failed'],
            'actual_wait' => $queue['actual_wait'],
            'expected_wait' => $queue['expected_wait'],
            'time_to_clear' => $queue['wait'],
            'paused' => $queue['paused'],
        ];
    }

    /**
     * Get the current status of Horizon.
     *
     * @return string
     */
    protected function status()
    {
        $masters = collect(app(MasterSupervisorRepository::class)->all());

        return match (true) {
            $masters->isEmpty() => 'inactive',
            $masters->contains(fn ($master) => $master->status === 'paused') => 'paused',
            default => 'running',
        };
    }
}
