# MCP Server

## Where to Find It

The MCP server is specific to this Horizon build and is configured in the `mcp` option of `config/horizon.php`. It needs the `laravel/mcp` package; search with `search-docs` for `"laravel mcp"` for the package itself.

## What to Watch For

### The local server is registered as soon as laravel/mcp is installed

```bash
composer require laravel/mcp
php artisan mcp:start horizon
```

Register `php artisan mcp:start horizon` as a stdio MCP server in the agent. Set `HORIZON_MCP_ENABLED=false` to not register it.

### Every tool is read-only and never returns job payloads

- `queue-overview`: whether Horizon runs, jobs per minute, recent and failed counts, and per queue the backlog, waits, time to clear, processes and paused state
- `list-supervisors`: masters and their supervisors, processes per queue, pool options, paused queues, uptime and memory against the limit
- `list-jobs`: jobs by status (`pending`, `reserved`, `delayed`, `completed`, `failed`, `silenced`), filtered by queue, tag or the dashboard's search phrase, paged with `cursor`
- `get-job`: one job with its masked arguments, attempts and limits, timings, worker, previous attempt failures, retries and exception
- `get-metrics`: throughput, runtime and totals per job class, queue or scheduled task, or one entry's snapshot history
- `get-trends`: backlog, wait and failures per queue over the trends window, and worker restarts by reason with insights
- `list-batches` and `get-batch`: batches with their progress, and a batch's failed jobs
- `get-redis-insight`: each Redis server's memory against `maxmemory`, its eviction policy assessed, fragmentation and evictions, the families of Horizon's keys and queue sizes in bytes, and the job classes with the largest payloads

Jobs are returned with their masked arguments and a few limits only. Exceptions are cut to `mcp.exception_length` characters (4000) unless `get-job` is called with `full_exception`.

### The web server is off by default and must sit behind authentication

```php
'mcp' => [
    'enabled' => env('HORIZON_MCP_ENABLED', true),
    'web' => [
        'enabled' => env('HORIZON_MCP_WEB_ENABLED', false),
        'path' => env('HORIZON_MCP_PATH'),
        'domain' => env('HORIZON_MCP_DOMAIN'),
        'middleware' => ['auth:sanctum'],
        'allow_local' => env('HORIZON_MCP_WEB_ALLOW_LOCAL', false),
    ],
    'exception_length' => 4000,
],
```

The server is then served at `/horizon/mcp` on Horizon's domain. Like the dashboard, it passes Sentinel first, then the configured middleware authenticate the agent, then the viewHorizon gate refuses anyone it does not allow with a 403. In the `local` environment that gate admits everyone, so the web server is not registered while `APP_ENV=local` unless `mcp.web.allow_local` (`HORIZON_MCP_WEB_ALLOW_LOCAL`) is true. Never allow it on a machine that others can reach.
