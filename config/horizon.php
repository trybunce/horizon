<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Job Lifecycle Log Channel
    |--------------------------------------------------------------------------
    |
    | When set, Horizon logs every transition a queued job makes to this log
    | channel. Each event uses a fixed level, so the channel's own level
    | controls the volume. Leave this empty to turn the logging off.
    |
    */

    'log_channel' => env('HORIZON_LOG_CHANNEL'),

    /*
    |--------------------------------------------------------------------------
    | Previous Attempt Failures
    |--------------------------------------------------------------------------
    |
    | When an attempt throws but the job will be retried, Horizon keeps the
    | failure so it can be shown with the job. This is the number of these
    | failures kept per job, oldest dropped first. Use 0 to keep none.
    |
    */

    'attempt_exceptions' => 1,

    /*
    |--------------------------------------------------------------------------
    | Release Stranded Unique Locks
    |--------------------------------------------------------------------------
    |
    | A job that is unique until processing keeps its lock when it fails
    | before it runs, such as when it is picked up after its retryUntil.
    | When enabled, Horizon releases the lock if the job still owns it.
    |
    */

    'release_stranded_unique_locks' => env('HORIZON_RELEASE_STRANDED_UNIQUE_LOCKS', true),

    /*
    |--------------------------------------------------------------------------
    | Lock Insights
    |--------------------------------------------------------------------------
    |
    | Horizon keeps track of the unique locks held by dispatched jobs and of
    | the dispatches that were skipped because a lock was held, which are
    | shown on the Locks & Limits screen. Disable this to store nothing.
    |
    */

    'lock_insights' => env('HORIZON_LOCK_INSIGHTS', true),

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    | The "reserved" and "delayed" values limit how long a job may stay in
    | the in progress and delayed views after it was reserved or should
    | have become available, so jobs lost by crashed workers age out.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
        'reserved' => 10080,
        'delayed' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Failure Groups
    |--------------------------------------------------------------------------
    |
    | Horizon groups failed jobs that fail the same way: the same job and
    | exception class, the same message once IDs, numbers, emails, paths
    | and the like are replaced, thrown from the same line of your code.
    | Add patterns to replace more of the message; they run in order
    | after the built-in ones, e.g. '/order #\w+/i' => 'order #{id}'.
    | Disable this to stop grouping failures; the groups expire later.
    |
    | Beyond "max_groups" groups, the least recently seen ones are dropped
    | first, though their failed jobs are kept. Use zero for no limit.
    |
    */

    'failure_groups' => [
        'enabled' => env('HORIZON_FAILURE_GROUPS', true),
        'normalizers' => [
            // '/order #\w+/i' => 'order #{id}',
        ],
        'max_groups' => 5000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Stopped Job Expiration
    |--------------------------------------------------------------------------
    |
    | When a running job is stopped from the dashboard, its worker is killed
    | and Redis later moves the job back onto its queue. Horizon remembers
    | stopped jobs for this many minutes so that copy fails at once. Keep
    | this above the connection's "retry_after" and longest job timeout.
    |
    */

    'cancel_expires' => 60,

    /*
    |--------------------------------------------------------------------------
    | Release Lost Jobs
    |--------------------------------------------------------------------------
    |
    | A job whose worker was killed stays reserved until the "retry_after" of
    | its connection runs out. When enabled, the master supervisor puts the
    | jobs of dead workers on its own machine back within a minute. Turn
    | this off if servers or containers share one host name, because a
    | master can only see the processes of the one that it runs in.
    |
    */

    'release_lost_jobs' => env('HORIZON_RELEASE_LOST_JOBS', true),

    /*
    |--------------------------------------------------------------------------
    | Moving Jobs
    |--------------------------------------------------------------------------
    |
    | Jobs waiting on a queue may be moved onto another queue from the queue
    | screen of the dashboard or with the "horizon:move" command. They are
    | moved in chunks, so Redis is never blocked long. A move filtered by
    | job name looks at no more than "max_scan" jobs of the queue.
    |
    */

    'move' => [
        'chunk' => 500,
        'max_scan' => 50000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    'silenced_tags' => [
        // 'notifications',
    ],

    /*
    |--------------------------------------------------------------------------
    | Automatic Tags
    |--------------------------------------------------------------------------
    |
    | Horizon automatically tags jobs with the Eloquent models attached to
    | them. You may disable this to keep only the tags your jobs declare
    | explicitly in their "tags" methods, saving reflection on dispatch.
    |
    */

    'auto_tags' => env('HORIZON_AUTO_TAGS', true),

    /*
    |--------------------------------------------------------------------------
    | Job Arguments
    |--------------------------------------------------------------------------
    |
    | Horizon stores a short summary of each job's arguments when the job is
    | dispatched so they may be shown and searched in the dashboard. Only
    | public properties of objects nested inside a job are ever captured.
    | Any argument whose name contains a "hidden" value, ignoring case and
    | separators, is masked at any depth. This list replaces the default.
    | The limits keep the stored summary small. Use zero for no limit.
    |
    */

    'job_arguments' => [
        'enabled' => env('HORIZON_JOB_ARGUMENTS', true),

        'hidden' => [
            'password', 'secret', 'token', 'api_key', 'apikey', 'authorization',
            'credit_card', 'card_number', 'cvv', 'private_key', 'pass', 'pwd',
            'credential', 'bearer', 'cookie', 'session', 'auth', 'access_key', 'signing_key',
        ],

        'ignored' => [
            // 'logger',
        ],

        'max_depth' => 4,
        'max_items' => 25,
        'max_string' => 200,
        'max_length' => 4096,
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    | Runtime and wait are moving averages: each job moves them by "alpha"
    | (0 to 1) toward its own value. The snapshot lock is held in seconds
    | (less 30) so only one server stores each scheduled snapshot.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
            'task' => 24,
        ],
        'ema_alpha' => 0.05,
        'snapshot_lock' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | Trends
    |--------------------------------------------------------------------------
    |
    | Horizon samples the length and actual wait of each queue once in every
    | interval (in minutes) and counts the failures of the same intervals.
    | The trends are kept for the retention period (in hours) and pruned.
    |
    */

    'trends' => [
        'interval' => 15,
        'retention' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Insights
    |--------------------------------------------------------------------------
    |
    | When enabled, workers measure the memory and CPU time of every job and
    | supervisors sample their workers and record why they were restarted.
    | Processes read this when they boot, so run horizon:terminate after.
    |
    | The first job of each worker loads classes and fills caches, so its
    | memory is not typical of the job. You may skip measuring that job.
    |
    */

    'insights' => [
        'enabled' => env('HORIZON_INSIGHTS', false),
        'skip_first_job' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Payload Sizes
    |--------------------------------------------------------------------------
    |
    | Horizon records the size of every payload pushed onto a queue, per job
    | class and per queue, in the trend intervals above. The sizes are kept
    | in the same Redis call that stores the pushed job, adding no trips.
    |
    | A "sample_rate" below 1 records only that share of the pushes, chosen
    | at random, so the counts (and the large_payloads alert) cover these.
    |
    | Payloads over "warn_bytes" are large: they are counted, listed for the
    | trends retention period and logged as a warning. Use 0 to never warn.
    |
    */

    'payloads' => [
        'enabled' => env('HORIZON_PAYLOAD_SIZES', true),
        'sample_rate' => 1.0,
        'warn_bytes' => 262144,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Insight
    |--------------------------------------------------------------------------
    |
    | Once per interval (in seconds), one master supervisor of the fleet reads
    | the memory, eviction policy and evictions of each Redis server Horizon
    | uses from INFO. Only these few fields are kept, never hosts or paths.
    |
    | The keyspace sample scans up to "max_keys" of Horizon's keys and asks
    | Redis how many bytes each takes, to show what Horizon's memory holds.
    | It stops early once it took "time_budget_ms" (checked between scans).
    | It also measures the jobs waiting on each queue of the supervisors.
    |
    */

    'redis_insight' => [
        'enabled' => env('HORIZON_REDIS_INSIGHT', true),
        'interval' => 300,
        'keyspace_sample' => true,
        'max_keys' => 2000,
        'time_budget_ms' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | Prometheus Export
    |--------------------------------------------------------------------------
    |
    | When enabled, Horizon serves its metrics for Prometheus to scrape. The
    | path defaults to "prometheus" below the Horizon path and the domain to
    | Horizon's domain. Metric names start with the prefix and underscore.
    |
    | This route has no session and skips Horizon's authorization, so only
    | the allowed IPs may scrape it: exact IPv4 or IPv6 addresses or CIDR
    | ranges, comma separated, or "*" for any. Others are refused (403).
    |
    | Behind a load balancer or proxy, the IP is the proxy's unless trusted
    | proxies are configured. The middleware run after the IP allowlist.
    |
    */

    'prometheus' => [
        'enabled' => env('HORIZON_PROMETHEUS_ENABLED', false),
        'path' => env('HORIZON_PROMETHEUS_PATH'),
        'domain' => env('HORIZON_PROMETHEUS_DOMAIN'),
        'allowed_ips' => env('HORIZON_PROMETHEUS_ALLOWED_IPS', '127.0.0.1,::1'),
        'middleware' => [],
        'prefix' => env('HORIZON_PROMETHEUS_PREFIX', 'horizon'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts
    |--------------------------------------------------------------------------
    |
    | When enabled, a live supervisor runs the checks below once per interval
    | (in seconds) across the fleet under a Redis lock. An alert is sent once
    | its condition held for the check's "for" seconds, then repeated with
    | "Still firing" at most once per cooldown (0 sends it once). When the
    | condition clears, a recovery goes out saying how long it lasted.
    |
    | After a deploy, notifications are held back for "suppress_after_deploy"
    | seconds. The checks and their timers keep running, so what still fires
    | when the quiet window ends is sent then. Recoveries are never held.
    |
    | Alerts go to every channel with a destination. An empty mail, Slack or
    | SMS channel uses the route given to Horizon::routeMailNotificationsTo
    | and its siblings. "routes" narrows the channels of a severity, e.g.
    | 'critical' => ['slack', 'sms']; severities not listed go everywhere.
    |
    | Every check accepts "enabled", "for", "threshold", "window", "severity"
    | (critical, warning or info) and "cooldown". Register your own checks,
    | which extend Laravel\Horizon\Alerts\Checks\Check, using the method
    | Horizon::alertCheck(MyCheck::class) in a service provider's boot.
    |
    | The "queues" overrides are keyed by queue or pool (comma-joined queues
    | of a supervisor that does not balance them), with or without their
    | connection. An entry for a queue beats one for its pool, otherwise
    | the lowest threshold wins. An integer 0 turns an entry off, while
    | the string "0" from env() is a threshold of 0. queue_wait reads
    | "waits" above by pool key when no override applies, and while it
    | covers a pool, LongWaitDetected notifications stand down for it.
    |
    | worker_crash_loop and memory_restarts need insights; stranded_lock and
    | limiter_drop need lock insights. limiter_drop "groups" are keyed by
    | limiter (optionally with its kind, e.g. "rate_limiter:uploads") or
    | by job class; "circuit_open" counts jobs an open throttle held back.
    |
    | redis_memory_high needs redis insight. It fires at the threshold's
    | percentage of maxmemory, on the Redis servers that have a limit. So
    | does redis_eviction_policy, which is critical for allkeys-* policies
    | (queued jobs may be evicted) and a warning for volatile-* policies.
    | large_payloads counts the payloads over "payloads.warn_bytes" above.
    |
    | horizon_down only runs from "php artisan horizon:check", which you
    | should schedule every minute; it exits non-zero while any check is
    | unhappy, so it may also serve as a health probe.
    |
    */

    'alerts' => [
        'enabled' => env('HORIZON_ALERTS', false),
        'channels' => [
            'mail' => env('HORIZON_ALERT_MAIL'),
            'slack' => env('HORIZON_ALERT_SLACK'),
            'sms' => env('HORIZON_ALERT_SMS'),
            'webhook' => env('HORIZON_ALERT_WEBHOOK'),
            'webhook_headers' => [],
            'webhook_timeout' => 5,
        ],
        'routes' => [],
        'interval' => 60,
        'cooldown' => 900,
        'suppress_after_deploy' => 300,
        'history' => 200,
        'checks' => [
            'horizon_down' => ['enabled' => true, 'for' => 120],
            'queue_wait' => ['enabled' => true, 'for' => 60, 'threshold' => 60, 'queues' => []],
            'queue_stalled' => ['enabled' => true, 'for' => 300],
            'queue_not_draining' => ['enabled' => true, 'for' => 300, 'threshold' => 900, 'window' => 600, 'queues' => []],
            'queue_paused' => ['enabled' => true, 'for' => 900],
            'failure_rate' => [
                'enabled' => true,
                'threshold' => 10,
                'window' => 300,
                'per' => 'queue', // or "job"
                'mode' => 'count', // or "percent"
                'min_jobs' => 20,
                'queues' => [],
                'jobs' => [],
            ],
            'failure_group_new' => ['enabled' => true, 'window' => 600, 'ignore' => []],
            'misconfiguration' => ['enabled' => true, 'cooldown' => 86400],
            'unserved_queue' => ['enabled' => true, 'for' => 300, 'ignore' => []],
            'supervisor_out_of_memory' => ['enabled' => true],
            'master_out_of_memory' => ['enabled' => true],
            'process_launch_failed' => ['enabled' => true],
            'worker_crash_loop' => ['enabled' => true, 'threshold' => 5, 'window' => 300],
            'memory_restarts' => ['enabled' => true, 'threshold' => 10, 'window' => 900],
            'job_timeout' => ['enabled' => true, 'threshold' => 5, 'window' => 600, 'jobs' => []],
            'reservation_expired' => ['enabled' => true],
            'stranded_lock' => ['enabled' => true, 'threshold' => 300],
            'limiter_drop' => ['enabled' => true, 'threshold' => 10, 'window' => 3600, 'circuit_open' => 0, 'groups' => []],
            'redis_memory_high' => ['enabled' => true, 'for' => 300, 'threshold' => 85],
            'redis_eviction_policy' => ['enabled' => true, 'cooldown' => 86400],
            'large_payloads' => ['enabled' => true, 'threshold' => 10, 'window' => 3600],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled Tasks
    |--------------------------------------------------------------------------
    |
    | Horizon records each run of your scheduled tasks for the Schedule screen.
    | "Run now" queues a job on the connection and queue below, which starts
    | the task in the background. Empty values use the application default.
    |
    */

    'schedule' => [
        'enabled' => env('HORIZON_SCHEDULE', true),
        'connection' => env('HORIZON_SCHEDULE_CONNECTION'),
        'queue' => env('HORIZON_SCHEDULE_QUEUE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP Server
    |--------------------------------------------------------------------------
    |
    | When the laravel/mcp package is installed, Horizon registers a read-only
    | MCP server that AI agents start with "php artisan mcp:start horizon".
    | Its tools report on queues, workers, jobs, metrics, trends and batches.
    |
    | Job payloads are never returned, only the masked job arguments and a
    | few limits such as tries and timeout. Exceptions are cut to the given
    | number of characters unless the agent asks for the full stack trace.
    |
    | The web server serves the same tools over HTTP. The path defaults to
    | "mcp" below the Horizon path and the domain to Horizon's domain. The
    | middleware run first, e.g. ['auth:sanctum'], then the viewHorizon gate
    | refuses anyone it does not allow (403). In the "local" environment the
    | gate admits everyone, so the web server is not registered while APP_ENV
    | is "local" unless "allow_local" is true. Never allow it on a machine
    | that others can reach.
    |
    */

    'mcp' => [
        'enabled' => env('HORIZON_MCP_ENABLED', true),
        'web' => [
            'enabled' => env('HORIZON_MCP_WEB_ENABLED', false),
            'path' => env('HORIZON_MCP_PATH'),
            'domain' => env('HORIZON_MCP_DOMAIN'),
            'middleware' => [],
            'allow_local' => env('HORIZON_MCP_WEB_ALLOW_LOCAL', false),
        ],
        'exception_length' => 4000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => [
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-1' => [
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ],

        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
