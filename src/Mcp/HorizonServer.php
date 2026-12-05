<?php

namespace Laravel\Horizon\Mcp;

use Laravel\Mcp\Server;

class HorizonServer extends Server
{
    /**
     * The name of the server.
     *
     * @var string
     */
    protected string $name = 'Horizon';

    /**
     * The version of the server.
     *
     * @var string
     */
    protected string $version = '1.0.0';

    /**
     * The instructions for the agents using the server.
     *
     * @var string
     */
    protected string $instructions = <<<'MARKDOWN'
        Laravel Horizon runs and monitors this application's Redis queues. Every tool is read-only.
        Start with queue-overview for the health of each queue, then list-supervisors for the workers.
        Use list-jobs and get-job to inspect jobs by status, queue, tag or a search of their class
        name and arguments, get-metrics and get-trends for throughput, runtime, backlog, wait and
        failures over time, and list-batches and get-batch for job batches. Job payloads are never
        returned; job arguments are masked and times are ISO 8601, durations in seconds.
    MARKDOWN;

    /**
     * The tools of the server.
     *
     * @var array<int, class-string<\Laravel\Mcp\Server\Tool>>
     */
    protected array $tools = [
        Tools\QueueOverview::class,
        Tools\ListSupervisors::class,
        Tools\ListJobs::class,
        Tools\ListFailureGroups::class,
        Tools\GetJob::class,
        Tools\GetMetrics::class,
        Tools\GetTrends::class,
        Tools\ListBatches::class,
        Tools\GetBatch::class,
        Tools\GetRedisInsight::class,
    ];
}
