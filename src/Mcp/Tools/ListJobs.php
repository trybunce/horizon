<?php

namespace Laravel\Horizon\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\ListsJobsByState;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListJobs extends Tool
{
    /**
     * The description of the tool.
     *
     * @var string
     */
    protected string $description = 'List the jobs Horizon tracks with a status, newest first (in progress: longest running first; delayed: soonest available first), with their masked arguments. Filter by queue, by tag, or by a search phrase like the dashboard: words match the class name or an argument name or value, "key: value" matches an argument. Pass next_cursor back as cursor for the next page.';

    /**
     * The statuses jobs can be listed by.
     *
     * @var array<int, string>
     */
    protected $statuses = ['pending', 'reserved', 'delayed', 'completed', 'failed', 'silenced'];

    /**
     * Handle the tool request.
     *
     * @param  \Laravel\Mcp\Request  $request
     * @return \Laravel\Mcp\Response
     */
    public function handle(Request $request)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in($this->statuses)],
            'queue' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
            'tag' => ['nullable', 'string', 'max:255'],
            'cursor' => ['nullable', 'integer', 'min:-1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $jobs = app(JobRepository::class);

        if (! $jobs instanceof ListsJobsByState) {
            return Response::error('The job repository can not list jobs by status.');
        }

        $filters = array_filter([
            'queue' => $validated['queue'] ?? null,
            'name' => $validated['search'] ?? null,
            'tag' => $validated['tag'] ?? null,
        ], fn ($value) => is_string($value) && trim($value) !== '');

        $limit = (int) ($validated['limit'] ?? 20);

        $matches = $jobs->getFiltered($validated['status'], $validated['cursor'] ?? -1, $filters)->values();

        $page = $matches->take($limit);

        return $this->json([
            'jobs' => $page->map(fn ($job) => $this->jobSummary($job))->all(),
            'next_cursor' => $matches->count() > $limit || $matches->count() === 50 ? $page->last()->index : null,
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
            'status' => $schema->string()->enum($this->statuses)->description('The status of the jobs: "reserved" jobs are in progress, "delayed" jobs wait for their delay or retry backoff.')->required(),
            'queue' => $schema->string()->description('Only list jobs of this queue.'),
            'search' => $schema->string()->description('A search phrase, e.g. "SendInvoice checkout_id: 3".'),
            'tag' => $schema->string()->description('Only list jobs with this tag, e.g. "App\\Models\\User:1".'),
            'cursor' => $schema->integer()->description('The next_cursor of the previous page.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('The number of jobs per page, 20 by default.'),
        ];
    }
}
