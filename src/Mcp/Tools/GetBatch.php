<?php

namespace Laravel\Horizon\Mcp\Tools;

use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetBatch extends Tool
{
    /**
     * The description of the tool.
     *
     * @var string
     */
    protected string $description = 'Get one job batch by ID with its progress and up to 50 of its failed jobs, with their masked arguments and the first line of their exception.';

    /**
     * Handle the tool request.
     *
     * @param  \Laravel\Mcp\Request  $request
     * @return \Laravel\Mcp\Response
     */
    public function handle(Request $request)
    {
        $validated = $request->validate([
            'id' => ['required', 'string', 'max:255'],
        ]);

        try {
            $batch = app(BatchRepository::class)->find($validated['id']);
        } catch (QueryException) {
            return Response::error('The job batches table could not be read.');
        }

        if (! $batch) {
            return Response::error("Batch [{$validated['id']}] was not found.");
        }

        return $this->json([
            'batch' => $this->batchSummary($batch),
            'failed_jobs' => app(JobRepository::class)
                ->getJobs(array_slice($batch->failedJobIds, 0, 50))
                ->map(fn ($job) => $this->jobSummary($job))
                ->values()
                ->all(),
        ]);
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
            'id' => $schema->string()->description('The ID of the batch.')->required(),
        ];
    }
}
