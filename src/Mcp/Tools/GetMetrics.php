<?php

namespace Laravel\Horizon\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetMetrics extends Tool
{
    /**
     * The description of the tool.
     *
     * @var string
     */
    protected string $description = 'Get the throughput, runtime (seconds), wait, failures and running totals of each measured job class, queue or scheduled task, busiest first. Throughput and failures count the stored snapshots, runtime and wait are the latest. Pass a name for that entry\'s snapshot history instead.';

    /**
     * The repository method suffix of each type of metrics.
     *
     * @var array<string, string>
     */
    protected $types = ['jobs' => 'Job', 'queues' => 'Queue', 'tasks' => 'Task'];

    /**
     * Handle the tool request.
     *
     * @param  \Laravel\Mcp\Request  $request
     * @return \Laravel\Mcp\Response
     */
    public function handle(Request $request)
    {
        $validated = $request->validate([
            'type' => ['nullable', 'in:jobs,queues,tasks'],
            'name' => ['nullable', 'string', 'max:1000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $type = $validated['type'] ?? 'jobs';
        $metrics = app(MetricsRepository::class);

        if (isset($validated['name'])) {
            return $this->history($metrics, $type, $validated['name']);
        }

        $items = collect($this->measured($metrics, $type))
            ->map(fn ($name) => $this->summarize($metrics, $type, $name))
            ->sortByDesc('throughput')
            ->values();

        return $this->json([
            'type' => $type,
            'total' => $items->count(),
            'items' => $items->take((int) ($validated['limit'] ?? 50))->all(),
        ]);
    }

    /**
     * Get the snapshot history of the given job class, queue or scheduled task.
     *
     * @param  \Laravel\Horizon\Contracts\MetricsRepository  $metrics
     * @param  string  $type
     * @param  string  $name
     * @return \Laravel\Mcp\Response
     */
    protected function history($metrics, $type, $name)
    {
        if (! in_array($name, $this->measured($metrics, $type), true)) {
            return Response::error("There are no metrics for [{$name}].");
        }

        return $this->json([
            'type' => $type,
            'name' => $name,
            'totals' => $this->totals($metrics, $type, $name),
            'snapshots' => $this->snapshots($metrics, $type, $name)->map(fn ($snapshot) => [
                'time' => $this->time($snapshot->time ?? null),
                ...$this->figures($type, collect([$snapshot])),
            ])->all(),
        ]);
    }

    /**
     * Summarize the stored snapshots of the given job class, queue or scheduled task.
     *
     * @param  \Laravel\Horizon\Contracts\MetricsRepository  $metrics
     * @param  string  $type
     * @param  string  $name
     * @return array
     */
    protected function summarize($metrics, $type, $name)
    {
        return [
            'name' => $name,
            ...$this->figures($type, $this->snapshots($metrics, $type, $name)),
            'totals' => $this->totals($metrics, $type, $name),
        ];
    }

    /**
     * Get the figures of the given snapshots: the sum of the counts and the latest runtime and wait.
     *
     * @param  string  $type
     * @param  \Illuminate\Support\Collection  $snapshots
     * @return array
     */
    protected function figures($type, Collection $snapshots)
    {
        $latest = $snapshots->last();

        return [
            'throughput' => $snapshots->sum(fn ($snapshot) => (int) ($snapshot->throughput ?? 0)),
            'runtime' => $this->seconds($latest->runtime ?? null),
            // Queues store their time to clear in seconds as their wait...
            'wait' => $type === 'queues' ? ($latest->wait ?? null) : $this->seconds($latest->wait ?? null),
            'failed' => $snapshots->sum(fn ($snapshot) => (int) ($snapshot->failed ?? 0)),
            'timed_out' => $snapshots->sum(fn ($snapshot) => (int) ($snapshot->timed_out ?? 0)),
        ];
    }

    /**
     * Get the names of the measured job classes, queues or scheduled tasks.
     *
     * @param  \Laravel\Horizon\Contracts\MetricsRepository  $metrics
     * @param  string  $type
     * @return array<int, string>
     */
    protected function measured($metrics, $type)
    {
        $method = 'measured'.ucfirst($type);

        return method_exists($metrics, $method) ? (array) $metrics->{$method}() : [];
    }

    /**
     * Get the stored snapshots of the given job class, queue or scheduled task.
     *
     * @param  \Laravel\Horizon\Contracts\MetricsRepository  $metrics
     * @param  string  $type
     * @param  string  $name
     * @return \Illuminate\Support\Collection
     */
    protected function snapshots($metrics, $type, $name)
    {
        $method = 'snapshotsFor'.$this->types[$type];

        return collect(method_exists($metrics, $method) ? $metrics->{$method}($name) : []);
    }

    /**
     * Get the running totals of the given job class, queue or scheduled task, if they are kept.
     *
     * @param  \Laravel\Horizon\Contracts\MetricsRepository  $metrics
     * @param  string  $type
     * @param  string  $name
     * @return array|null
     */
    protected function totals($metrics, $type, $name)
    {
        $method = 'totalsFor'.$this->types[$type];

        return method_exists($metrics, $method) ? $metrics->{$method}($name) : null;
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

    /**
     * Get the tool's input schema.
     *
     * @param  \Illuminate\Contracts\JsonSchema\JsonSchema  $schema
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(array_keys($this->types))->description('Job classes, queues or scheduled tasks, "jobs" by default.'),
            'name' => $schema->string()->description('A job class, queue or scheduled task to get the snapshot history of.'),
            'limit' => $schema->integer()->min(1)->max(200)->description('The number of entries listed, 50 by default.'),
        ];
    }
}
