<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Support\Collection;
use Laravel\Horizon\Contracts\MetricsRepository;

class MetricsOverviewController extends Controller
{
    /**
     * The metrics repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\MetricsRepository
     */
    public $metrics;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Contracts\MetricsRepository  $metrics
     * @return void
     */
    public function __construct(MetricsRepository $metrics)
    {
        parent::__construct();

        $this->metrics = $metrics;
    }

    /**
     * Get the metrics of every measured job, queue or scheduled task and their snapshots combined.
     *
     * @param  string  $type
     * @return array
     */
    public function show($type)
    {
        $snapshots = collect($this->measured($type))
            ->mapWithKeys(fn ($name) => [$name => collect($this->snapshotsOf($type, $name))]);

        return [
            'items' => $snapshots->map(fn ($snapshots, $name) => $this->summarize($name, $snapshots, $type))->values(),
            'snapshots' => $this->combine($snapshots->flatten(1)),
        ];
    }

    /**
     * Get the names of the measured jobs, queues or scheduled tasks.
     *
     * @param  string  $type
     * @return array
     */
    protected function measured($type)
    {
        return match ($type) {
            'jobs' => $this->metrics->measuredJobs(),
            'tasks' => method_exists($this->metrics, 'measuredTasks') ? $this->metrics->measuredTasks() : [],
            default => $this->metrics->measuredQueues(),
        };
    }

    /**
     * Get the snapshots of the given job, queue or scheduled task.
     *
     * @param  string  $type
     * @param  string  $name
     * @return array
     */
    protected function snapshotsOf($type, $name)
    {
        return match ($type) {
            'jobs' => $this->metrics->snapshotsForJob($name),
            'tasks' => method_exists($this->metrics, 'snapshotsForTask') ? $this->metrics->snapshotsForTask($name) : [],
            default => $this->metrics->snapshotsForQueue($name),
        };
    }

    /**
     * Summarize the stored snapshots of a job, queue or scheduled task.
     *
     * Throughput and failures are counted over all stored snapshots, runtime and wait are the latest.
     * With insights, the peak memory is the highest, the heap growth the sum and the CPU time the latest.
     *
     * @param  string  $name
     * @param  \Illuminate\Support\Collection  $snapshots
     * @param  string  $type
     * @return array
     */
    protected function summarize($name, Collection $snapshots, $type)
    {
        $latest = $snapshots->last();

        return [
            'name' => $name,
            'throughput' => $snapshots->sum(fn ($snapshot) => (int) $snapshot->throughput),
            'runtime' => $this->seconds($latest->runtime ?? null),
            'wait' => $type === 'jobs' ? $this->seconds($latest->wait ?? null) : ($latest->wait ?? null),
            'failed' => $snapshots->sum(fn ($snapshot) => (int) ($snapshot->failed ?? 0)),
            'timed_out' => $snapshots->sum(fn ($snapshot) => (int) ($snapshot->timed_out ?? 0)),
        ] + ($this->insights() ? [
            'peak_memory' => $snapshots->max(fn ($snapshot) => $snapshot->peak_memory ?? null),
            'heap_growth' => $this->sumOrNull($snapshots, 'heap_growth'),
            'cpu' => $this->seconds($latest->cpu ?? null),
        ] : []);
    }

    /**
     * Combine the snapshots taken in the same minute into one.
     *
     * The runtime and CPU time are weighted by throughput, so they are null for a minute in which no job ran.
     *
     * @param  \Illuminate\Support\Collection  $snapshots
     * @return \Illuminate\Support\Collection
     */
    protected function combine(Collection $snapshots)
    {
        return $snapshots->groupBy(fn ($snapshot) => intdiv((int) $snapshot->time, 60))
            ->sortKeys()
            ->map(function ($snapshots) {
                $measured = $snapshots->filter(fn ($snapshot) => (int) $snapshot->throughput > 0 && is_numeric($snapshot->runtime ?? null));

                $throughput = $measured->sum(fn ($snapshot) => (int) $snapshot->throughput);

                return [
                    'time' => $snapshots->min('time'),
                    'throughput' => $snapshots->sum(fn ($snapshot) => (int) $snapshot->throughput),
                    'runtime' => $throughput > 0
                        ? $this->seconds($measured->sum(fn ($snapshot) => $snapshot->throughput * $snapshot->runtime) / $throughput)
                        : null,
                    'failed' => $snapshots->sum(fn ($snapshot) => (int) ($snapshot->failed ?? 0)),
                    'timed_out' => $snapshots->sum(fn ($snapshot) => (int) ($snapshot->timed_out ?? 0)),
                ] + ($this->insights() ? $this->combineResources($snapshots) : []);
            })
            ->values();
    }

    /**
     * Combine the memory and CPU figures of the snapshots taken in the same minute.
     *
     * @param  \Illuminate\Support\Collection  $snapshots
     * @return array
     */
    protected function combineResources(Collection $snapshots)
    {
        $measured = $snapshots->filter(fn ($snapshot) => (int) $snapshot->throughput > 0 && is_numeric($snapshot->cpu ?? null));

        $throughput = $measured->sum(fn ($snapshot) => (int) $snapshot->throughput);

        return [
            'peak_memory' => $snapshots->max(fn ($snapshot) => $snapshot->peak_memory ?? null),
            'heap_growth' => $this->sumOrNull($snapshots, 'heap_growth'),
            'cpu' => $throughput > 0
                ? $this->seconds($measured->sum(fn ($snapshot) => $snapshot->throughput * $snapshot->cpu) / $throughput)
                : null,
        ];
    }

    /**
     * Sum the given attribute of the snapshots, or null when none of them has it.
     *
     * @param  \Illuminate\Support\Collection  $snapshots
     * @param  string  $attribute
     * @return int|null
     */
    protected function sumOrNull(Collection $snapshots, $attribute)
    {
        $values = $snapshots->map(fn ($snapshot) => $snapshot->{$attribute} ?? null)->filter(fn ($value) => is_numeric($value));

        return $values->isEmpty() ? null : (int) $values->sum();
    }

    /**
     * Determine if the memory and CPU figures should be included.
     *
     * @return bool
     */
    protected function insights()
    {
        return (bool) config('horizon.insights.enabled', false);
    }

    /**
     * Convert the given milliseconds to seconds.
     *
     * @param  mixed  $milliseconds
     * @return float|null
     */
    protected function seconds($milliseconds)
    {
        return is_numeric($milliseconds) ? round($milliseconds / 1000, 3) : null;
    }
}
