<?php

namespace Laravel\Horizon\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetJob extends Tool
{
    /**
     * The description of the tool.
     *
     * @var string
     */
    protected string $description = 'Get one job by ID: its masked arguments, attempts and limits (tries, max exceptions, timeout, backoff, retry until), tags, timings, the worker process and host that ran it, the failures of previous attempts, its retries and its exception, cut short unless full_exception is true. The job payload is never returned.';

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
            'full_exception' => ['nullable', 'boolean'],
        ]);

        $job = app(JobRepository::class)->getJobs([$validated['id']])->first();

        if (! $job) {
            return Response::error("Job [{$validated['id']}] was not found.");
        }

        $full = (bool) ($validated['full_exception'] ?? false);

        $payload = $this->payload($job);

        return $this->json([
            'id' => $job->id,
            'name' => $job->name,
            'connection' => $job->connection,
            'queue' => $job->queue,
            'status' => $job->status,
            'attempts' => $payload['attempts'] ?? null,
            'arguments' => json_decode($job->arguments ?? 'null', true),
            'limits' => [
                'tries' => $payload['maxTries'] ?? null,
                'max_exceptions' => $payload['maxExceptions'] ?? null,
                'timeout' => $payload['timeout'] ?? null,
                'backoff' => $payload['backoff'] ?? null,
                'retry_until' => $this->time($payload['retryUntil'] ?? null),
            ],
            'tags' => $payload['tags'] ?? [],
            'timings' => [
                'pushed_at' => $this->time($payload['pushedAt'] ?? null),
                'reserved_at' => $this->time($job->reserved_at),
                'available_at' => $this->time($job->available_at),
                'completed_at' => $this->time($job->completed_at),
                'failed_at' => $this->time($job->failed_at),
            ],
            'worker' => [
                'pid' => is_numeric($job->pid) ? (int) $job->pid : null,
                'host' => $job->host,
            ],
            'retry_of' => $payload['retry_of'] ?? null,
            'retries' => collect(json_decode($job->retried_by ?? '[]', true) ?: [])
                ->map(fn ($retry) => [
                    'id' => $retry['id'] ?? null,
                    'status' => $retry['status'] ?? null,
                    'retried_at' => $this->time($retry['retried_at'] ?? null),
                ])
                ->all(),
            'previous_attempts' => collect(json_decode($job->previous_attempts ?? '[]', true) ?: [])
                ->map(fn ($attempt) => [
                    'attempt' => $attempt['attempt'] ?? null,
                    'type' => $attempt['type'] ?? null,
                    'class' => $attempt['class'] ?? null,
                    'message' => $attempt['message'] ?? null,
                    'at' => $this->time($attempt['at'] ?? null),
                    'trace' => $this->truncate($attempt['trace'] ?? null, $full),
                ])
                ->all(),
            'exception' => $this->truncate($job->exception, $full),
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
            'id' => $schema->string()->description('The ID of the job.')->required(),
            'full_exception' => $schema->boolean()->description('Return the full exception and stack traces instead of cutting them short.'),
        ];
    }
}
