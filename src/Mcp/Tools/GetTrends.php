<?php

namespace Laravel\Horizon\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\Contracts\TrendRepository;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetTrends extends Tool
{
    /**
     * The description of the tool.
     *
     * @var string
     */
    protected string $description = 'Get the trends of each queue over the trends window: the latest and peak backlog, the latest and peak wait (seconds) and the failures, sampled once per interval. Pass a queue for its full series. With insights enabled, also the worker restarts by reason.';

    /**
     * Handle the tool request.
     *
     * @param  \Laravel\Mcp\Request  $request
     * @return \Laravel\Mcp\Response
     */
    public function handle(Request $request)
    {
        $validated = $request->validate([
            'queue' => ['nullable', 'string', 'max:255'],
        ]);

        $trends = app(TrendRepository::class)->get();

        $labels = $trends['labels'];

        $queues = collect(array_keys((array) $trends['workload']))
            ->when(isset($validated['queue']), fn ($queues) => $queues->filter(fn ($queue) => $queue === $validated['queue']))
            ->map(function ($queue) use ($trends, $labels, $validated) {
                $backlog = $trends['workload']->{$queue} ?? [];
                $wait = $trends['wait']->{$queue} ?? [];
                $failures = $trends['failures']->{$queue} ?? [];

                return [
                    'queue' => $queue,
                    'backlog' => $this->summarize($backlog),
                    'wait' => $this->summarize($wait),
                    'failures' => ['total' => array_sum(array_filter($failures, 'is_numeric'))],
                ] + (isset($validated['queue']) ? ['series' => $this->series($labels, $backlog, $wait, $failures)] : []);
            })
            ->values();

        return $this->json([
            'window' => [
                'from' => $this->time($labels[0] ?? null),
                'to' => $this->time(end($labels) ?: null),
                'interval_minutes' => max((int) config('horizon.trends.interval', 15), 1),
            ],
            'queues' => $queues->all(),
        ] + (config('horizon.insights.enabled', false) ? ['restarts' => $this->restarts()] : []));
    }

    /**
     * Get the latest and highest of the sampled values.
     *
     * @param  array  $values
     * @return array{latest: int|float|null, peak: int|float|null}
     */
    protected function summarize(array $values)
    {
        $sampled = array_values(array_filter($values, 'is_numeric'));

        return [
            'latest' => $sampled ? end($sampled) : null,
            'peak' => $sampled ? max($sampled) : null,
        ];
    }

    /**
     * Get the sampled buckets of a queue.
     *
     * @param  array  $labels
     * @param  array  $backlog
     * @param  array  $wait
     * @param  array  $failures
     * @return array
     */
    protected function series(array $labels, array $backlog, array $wait, array $failures)
    {
        return collect($labels)
            ->map(fn ($label, $index) => [
                'time' => $this->time($label),
                'backlog' => $backlog[$index] ?? null,
                'wait' => $wait[$index] ?? null,
                'failures' => $failures[$index] ?? null,
            ])
            ->reject(fn ($bucket) => is_null($bucket['backlog']) && is_null($bucket['wait']) && is_null($bucket['failures']))
            ->values()
            ->all();
    }

    /**
     * Get the number of worker restarts over the window for each reason that occurred.
     *
     * @return object
     */
    protected function restarts()
    {
        return (object) collect((array) app(InsightsRepository::class)->restarts()['reasons'])
            ->map(fn ($counts) => (int) array_sum(array_filter((array) $counts, 'is_numeric')))
            ->filter()
            ->all();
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
            'queue' => $schema->string()->description('A queue to get the full series of.'),
        ];
    }
}
