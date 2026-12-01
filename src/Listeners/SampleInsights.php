<?php

namespace Laravel\Horizon\Listeners;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Events\SupervisorLooped;
use Laravel\Horizon\MemoryLimit;
use Laravel\Horizon\ProcessResources;

class SampleInsights
{
    /**
     * How many seconds to wait in between each sample of a process.
     *
     * @var int
     */
    public $frequency = 10;

    /**
     * The time each supervisor and master was last sampled.
     *
     * @var array<string, float>
     */
    public $lastSampled = [];

    /**
     * The CPU time of each worker process at the last sample of its supervisor.
     *
     * @var array<string, array<int, float>>
     */
    public $cpu = [];

    /**
     * Sample the memory and CPU time of the supervisor's worker processes.
     *
     * The CPU time used since the last sample is that of every worker running now, less what it had
     * used at the last sample. Workers that started since then count from zero. The first sample
     * of a supervisor, or the first after the workers could not be read, only records the CPU
     * time to compare with.
     *
     * @param  \Laravel\Horizon\Events\SupervisorLooped  $event
     * @return void
     */
    public function handle(SupervisorLooped $event)
    {
        $supervisor = $event->supervisor;

        if (is_null($elapsed = $this->due('supervisor:'.$supervisor->name))) {
            return;
        }

        $pids = $supervisor->processPools
            ->flatMap(fn ($pool) => $pool->runningProcesses())
            ->map(fn ($process) => $process->getPid())
            ->filter()
            ->values()
            ->all();

        $usage = app(ProcessResources::class)->get($pids);

        $measured = empty($pids) || ! empty($usage);

        $previous = $this->cpu[$supervisor->name] ?? null;

        $this->cpu[$supervisor->name] = $measured ? array_map(fn ($process) => $process['cpu'], $usage) : null;

        $cpu = collect($usage)->map(fn ($process, $pid) => max($process['cpu'] - ($previous[$pid] ?? 0), 0))->sum();

        app(InsightsRepository::class)->recordSupervisorSample($supervisor->name, [
            'memory' => (int) round($supervisor->memoryUsage() * 1024 * 1024),
            'limit' => MemoryLimit::toBytes($supervisor->options->memory),
            'host' => (string) gethostname(),
            'worker_memory' => $measured ? (int) collect($usage)->sum('memory') : null,
            'worker_cpu' => $measured && ! is_null($previous) && $elapsed > 0 ? (float) $cpu : null,
            'wall' => $elapsed,
            'workers' => $supervisor->processPools
                ->mapWithKeys(fn ($pool) => [$pool->queue() => count($pool->processes())])
                ->all(),
        ]);
    }

    /**
     * Sample the memory of the master supervisor.
     *
     * @param  \Laravel\Horizon\Events\MasterSupervisorLooped  $event
     * @return void
     */
    public function master(MasterSupervisorLooped $event)
    {
        $master = $event->master;

        if (is_null($this->due('master:'.$master->name))) {
            return;
        }

        app(InsightsRepository::class)->recordMasterSample($master->name, [
            'memory' => (int) round($master->memoryUsage() * 1024 * 1024),
            'limit' => MemoryLimit::toBytes(config('horizon.memory_limit', 64)),
            'host' => (string) gethostname(),
        ]);
    }

    /**
     * Determine if the given process is due a sample and get the seconds since its last one.
     *
     * Returns null when insights are off or the last sample is too recent, and zero on the first sample.
     *
     * @param  string  $process
     * @return float|null
     */
    protected function due($process)
    {
        if (! config('horizon.insights.enabled', false)) {
            return null;
        }

        $now = CarbonImmutable::now()->getPreciseTimestamp(3) / 1000;

        $elapsed = isset($this->lastSampled[$process]) ? $now - $this->lastSampled[$process] : 0.0;

        if (isset($this->lastSampled[$process]) && $elapsed < $this->frequency) {
            return null;
        }

        $this->lastSampled[$process] = $now;

        return $elapsed;
    }
}
