<?php

namespace Laravel\Horizon\Mcp\Tools;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\QueuePauser;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListSupervisors extends Tool
{
    /**
     * The description of the tool.
     *
     * @var string
     */
    protected string $description = 'List the running Horizon master supervisors and their supervisors (worker pools): worker processes per queue, pool options such as balancing, process limits, worker memory limit (MB), timeout and tries, the paused queues, uptime and each master and supervisor\'s memory against its limit.';

    /**
     * The pool options that are listed.
     *
     * @var array<int, string>
     */
    protected $options = [
        'connection', 'queue', 'balance', 'autoScalingStrategy', 'minProcesses', 'maxProcesses',
        'balanceMaxShift', 'balanceCooldown', 'memory', 'timeout', 'maxTries', 'backoff',
        'maxTime', 'maxJobs', 'sleep', 'rest', 'nice', 'force', 'queueWeights',
    ];

    /**
     * Handle the tool request.
     *
     * @param  \Laravel\Mcp\Request  $request
     * @return \Laravel\Mcp\Response
     */
    public function handle(Request $request)
    {
        $supervisors = collect(app(SupervisorRepository::class)->all())->sortBy('name')->groupBy('master');

        return $this->json([
            'masters' => collect(app(MasterSupervisorRepository::class)->all())
                ->sortBy('name')
                ->map(fn ($master) => [
                    ...$this->process($master),
                    'environment' => $master->environment,
                    'supervisors' => ($supervisors->get($master->name) ?? collect())
                        ->map(fn ($supervisor) => $this->supervisor($supervisor))
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * Get the details of the given supervisor and its pool.
     *
     * @param  object  $supervisor
     * @return array
     */
    protected function supervisor($supervisor)
    {
        $options = (array) $supervisor->options;

        return [
            ...$this->process($supervisor),
            'processes' => (object) ($supervisor->processes ?? []),
            'options' => Arr::only($options, $this->options),
            'paused_queues' => $this->pausedQueues($options['connection'] ?? null, $options['queue'] ?? ''),
        ];
    }

    /**
     * Get the status, uptime and memory of the given master or supervisor process.
     *
     * @param  object  $process
     * @return array
     */
    protected function process($process)
    {
        return [
            'name' => $process->name,
            'status' => $process->status,
            'pid' => is_numeric($process->pid) ? (int) $process->pid : null,
            'uptime_seconds' => is_numeric($process->started_at ?? null)
                ? max(CarbonImmutable::now()->getTimestamp() - (int) $process->started_at, 0)
                : null,
            'memory_mb' => $this->megabytes($process->memory ?? null),
            'memory_limit_mb' => $this->megabytes($process->memory_limit ?? null),
        ];
    }

    /**
     * Get the paused queues of the given comma-joined queues.
     *
     * @param  string|null  $connection
     * @param  string  $queues
     * @return array<int, string>
     */
    protected function pausedQueues($connection, $queues)
    {
        if (! is_string($connection)) {
            return [];
        }

        $pauser = app(QueuePauser::class);

        return array_values(array_filter(
            explode(',', (string) $queues), fn ($queue) => $queue !== '' && $pauser->isPaused($connection, $queue)
        ));
    }
}
