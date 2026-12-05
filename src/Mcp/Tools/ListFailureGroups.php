<?php

namespace Laravel\Horizon\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListFailureGroups extends Tool
{
    /**
     * The description of the tool.
     *
     * @var string
     */
    protected string $description = 'List the groups of failed jobs that failed the same way: the same job and exception class, the same message once IDs, numbers and the like are replaced, thrown from the same line of code. Most recently seen first, or most failed first, with how often each failed, its queues, whether it was resolved or came back after it was (regressed), and a sample message. Pass next_cursor back as cursor for the next page.';

    /**
     * Handle the tool request.
     *
     * @param  \Laravel\Mcp\Request  $request
     * @return \Laravel\Mcp\Response
     */
    public function handle(Request $request)
    {
        $validated = $request->validate([
            'sort' => ['nullable', Rule::in(['last_seen', 'count'])],
            'state' => ['nullable', Rule::in(['open', 'resolved'])],
            'job' => ['nullable', 'string', 'max:255'],
            'queue' => ['nullable', 'string', 'max:255'],
            'cursor' => ['nullable', 'integer', 'min:-1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        if (! config('horizon.failure_groups.enabled', true)) {
            return Response::error('Failure groups are disabled (horizon.failure_groups.enabled).');
        }

        $filters = array_filter([
            'state' => $validated['state'] ?? null,
            'job' => $validated['job'] ?? null,
            'queue' => $validated['queue'] ?? null,
        ], fn ($value) => is_string($value) && trim($value) !== '');

        $limit = (int) ($validated['limit'] ?? 20);

        $groups = app(FailureGroupRepository::class)->paginate(
            $validated['cursor'] ?? null, $limit + 1, $validated['sort'] ?? 'last_seen', $filters
        );

        $page = $groups->take($limit)->values();

        return $this->json([
            'groups' => $page->map(fn ($group) => [
                'fingerprint' => $group->fingerprint,
                'job' => $group->job,
                'exception' => $group->exception,
                'sample_message' => $this->truncate($group->message),
                'frame' => $group->frame,
                'queues' => $group->queues,
                'count' => $group->count,
                'first_seen' => $this->time($group->first_seen),
                'last_seen' => $this->time($group->last_seen),
                'state' => $group->state,
                'regressed' => $group->regressed,
            ])->all(),
            'next_cursor' => $groups->count() > $limit ? $page->last()->index : null,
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
            'sort' => $schema->string()->enum(['last_seen', 'count'])->description('"last_seen" (the default) lists the most recently seen groups first, "count" the most failed.'),
            'state' => $schema->string()->enum(['open', 'resolved'])->description('Only list the open or the resolved groups.'),
            'job' => $schema->string()->description('Only list the groups of jobs whose class name contains this, e.g. "SendInvoice".'),
            'queue' => $schema->string()->description('Only list the groups that failed on this queue.'),
            'cursor' => $schema->integer()->description('The next_cursor of the previous page.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('The number of groups per page, 20 by default.'),
        ];
    }
}
