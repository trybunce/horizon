<?php

namespace Laravel\Horizon\Mcp\Tools;

use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListBatches extends Tool
{
    /**
     * The description of the tool.
     *
     * @var string
     */
    protected string $description = 'List the job batches, newest first, with their progress and failed job count. Search by batch name or ID. Pass next_cursor back as cursor for the next page.';

    /**
     * Handle the tool request.
     *
     * @param  \Laravel\Mcp\Request  $request
     * @return \Laravel\Mcp\Response
     */
    public function handle(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'cursor' => ['nullable', 'string', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);
        $cursor = $validated['cursor'] ?? null;

        try {
            $batches = collect(isset($validated['search']) && $validated['search'] !== ''
                ? $this->search($validated['search'], $limit, $cursor)
                : app(BatchRepository::class)->get($limit, $cursor));
        } catch (QueryException) {
            return Response::error('The job batches table could not be read.');
        }

        return $this->json([
            'batches' => $batches->map(fn ($batch) => $this->batchSummary($batch))->values()->all(),
            'next_cursor' => $batches->count() === $limit ? $batches->last()->id : null,
        ]);
    }

    /**
     * Search the batches by name or ID.
     *
     * @param  string  $query
     * @param  int  $limit
     * @param  string|null  $before
     * @return array<int, \Illuminate\Bus\Batch>
     */
    protected function search($query, $limit, $before)
    {
        $query = str_replace(['%', '_'], ['\%', '\_'], $query);

        return DB::connection(config('queue.batching.database'))
            ->table(config('queue.batching.table', 'job_batches'))
            ->where(fn ($q) => $q->where('name', 'like', "%{$query}%")->orWhere('id', 'like', "%{$query}%"))
            ->when($before, fn ($q, $before) => $q->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id')
            ->map(fn ($id) => app(BatchRepository::class)->find($id))
            ->filter()
            ->values()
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
            'search' => $schema->string()->description('A part of the batch name or ID.'),
            'cursor' => $schema->string()->description('The next_cursor of the previous page.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('The number of batches per page, 20 by default.'),
        ];
    }
}
