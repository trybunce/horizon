<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Laravel\Horizon\Contracts\ExportsMeasurements;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\PayloadSizeRepository;
use Laravel\Horizon\Contracts\RedisInsightRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;

class PrometheusExporter implements ExportsMeasurements
{
    /**
     * The metrics repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\MetricsRepository
     */
    public $metrics;

    /**
     * The workload repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\WorkloadRepository
     */
    public $workload;

    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * The supervisor repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\SupervisorRepository
     */
    public $supervisors;

    /**
     * The master supervisor repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\MasterSupervisorRepository
     */
    public $masters;

    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queue;

    /**
     * Create a new exporter instance.
     *
     * @param  \Laravel\Horizon\Contracts\MetricsRepository  $metrics
     * @param  \Laravel\Horizon\Contracts\WorkloadRepository  $workload
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Laravel\Horizon\Contracts\SupervisorRepository  $supervisors
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @param  \Illuminate\Contracts\Queue\Factory  $queue
     * @return void
     */
    public function __construct(
        MetricsRepository $metrics,
        WorkloadRepository $workload,
        JobRepository $jobs,
        SupervisorRepository $supervisors,
        MasterSupervisorRepository $masters,
        QueueFactory $queue,
    ) {
        $this->metrics = $metrics;
        $this->workload = $workload;
        $this->jobs = $jobs;
        $this->supervisors = $supervisors;
        $this->masters = $masters;
        $this->queue = $queue;
    }

    /**
     * Get the current measurements of Horizon in the Prometheus text format.
     *
     * Gathering the measurements only reads from Redis. The memory and CPU figures and the
     * worker restarts are only exported when insights are enabled.
     *
     * @return string
     */
    public function export()
    {
        $started = hrtime(true);

        $insights = (bool) config('horizon.insights.enabled', false);

        $supervisors = collect($this->supervisors->all())->sortBy('name')->values();

        $masters = collect($this->masters->all())->sortBy('name')->values();

        $workload = $this->workloadByQueue();

        $families = [
            ...$this->measuredFamilies('job', 'job_class', 'of the class', $this->metrics->measuredJobs(), $insights),
            ...$this->measuredFamilies('queue', 'queue', 'on the queue', $this->metrics->measuredQueues(), $insights),
            ...$this->workloadFamilies($workload),
            ...$this->jobFamilies($workload),
            ...$this->failureGroupFamilies(),
            ...$this->supervisorFamilies($supervisors, $insights),
            ...$this->masterFamilies($masters),
            $this->gauge('up', 'Whether a master supervisor reports in.', [[[], $masters->isNotEmpty()]]),
            $this->gauge('info', 'Information about this Horizon installation, always 1.', [
                [['name' => (string) config('horizon.name')], 1],
            ]),
        ];

        array_push($families, ...$this->redisFamilies(), ...$this->payloadFamilies());

        $families[] = $this->gauge('scrape_duration_seconds', 'Seconds it took to gather these metrics.', [
            [[], round((hrtime(true) - $started) / 1e9, 6)],
        ]);

        return $this->render($families);
    }

    /**
     * Get the content type of the Prometheus text format.
     *
     * @return string
     */
    public function contentType()
    {
        return 'text/plain; version=0.0.4; charset=utf-8';
    }

    /**
     * Get the metric families of the measured job classes or queues.
     *
     * The counters are the running totals, which carry on across snapshots. Runtime, wait and
     * CPU time are moving averages, converted from milliseconds to seconds.
     *
     * @param  string  $type
     * @param  string  $label
     * @param  string  $subject
     * @param  array<int, string>  $names
     * @param  bool  $insights
     * @return array<int, array{name: string, type: string, help: string, samples: array}>
     */
    protected function measuredFamilies($type, $label, $subject, array $names, $insights)
    {
        $samples = [];

        // The repository reads each measure through a method per type, such as "runtimeForJob"...
        $method = fn ($measure) => method_exists($this->metrics, $measure.'For'.ucfirst($type))
            ? $measure.'For'.ucfirst($type)
            : null;

        foreach ($names as $name) {
            $labels = [$label => (string) $name];

            if ($totals = $method('totals')) {
                foreach ($this->metrics->{$totals}($name) as $counter => $total) {
                    $samples[$counter][] = [$labels, $total];
                }
            }

            $samples['runtime'][] = [$labels, $this->seconds($this->metrics->{$method('runtime')}($name))];

            if (($wait = $method('wait')) && ! is_null($wait = $this->metrics->{$wait}($name))) {
                $samples['wait'][] = [$labels, $this->seconds($wait)];
            }

            if ($insights && ($resources = $method('resources'))) {
                $resources = $this->metrics->{$resources}($name);

                if (! is_null($resources['peak_memory'])) {
                    $samples['peak_memory'][] = [$labels, $resources['peak_memory']];
                }

                if (! is_null($resources['cpu'])) {
                    $samples['heap_growth'][] = [$labels, $resources['total_heap_growth']];
                    $samples['cpu'][] = [$labels, $this->seconds($resources['cpu'])];
                }
            }
        }

        return [
            $this->counter($type.'_processed_total', "Jobs {$subject} that were processed.", $samples['processed'] ?? []),
            $this->counter($type.'_failed_total', "Jobs {$subject} that failed.", $samples['failed'] ?? []),
            $this->counter($type.'_retried_total', "Jobs {$subject} that were released to be retried.", $samples['released'] ?? []),
            $this->counter($type.'_timed_out_total', "Jobs {$subject} that timed out.", $samples['timed_out'] ?? []),
            $this->gauge($type.'_runtime_seconds', "Moving average runtime of the jobs {$subject}.", $samples['runtime'] ?? []),
            $this->gauge($type.'_wait_seconds', "Moving average time the jobs {$subject} waited to be picked up.", $samples['wait'] ?? []),
            $this->gauge($type.'_memory_peak_bytes', "Peak memory of the workers running jobs {$subject} since the last snapshot.", $samples['peak_memory'] ?? []),
            $this->gauge($type.'_memory_growth_bytes', "Net memory growth of the workers over all jobs {$subject}. May go down.", $samples['heap_growth'] ?? []),
            $this->gauge($type.'_cpu_seconds', "Moving average CPU time of the jobs {$subject}.", $samples['cpu'] ?? []),
        ];
    }

    /**
     * Get the workload of every queue being worked, one by one.
     *
     * The queues of a group worked by the same processes, such as "high,low", are listed one by one
     * with the processes of the whole group. Their time to clear includes the queues before them.
     *
     * @return array<int, array{labels: array{queue: string, connection: string, group: string}, length: int, oldest: float|null, processes: int, paused: bool, wait: float}>
     */
    protected function workloadByQueue()
    {
        return collect($this->workload->get())
            ->sortBy(fn ($group) => ($group['connection'] ?? '').':'.$group['name'])
            ->flatMap(function ($group) {
                return collect($group['split_queues'] ?? [$group])->map(fn ($queue) => [
                    'labels' => [
                        'queue' => (string) $queue['name'],
                        'connection' => (string) ($group['connection'] ?? ''),
                        'group' => (string) $group['name'],
                    ],
                    'length' => (int) $queue['length'],
                    'oldest' => $queue['actual_wait'] ?? null,
                    'processes' => (int) $group['processes'],
                    'paused' => (bool) ($queue['paused'] ?? false),
                    'wait' => (float) $queue['wait'],
                ]);
            })
            ->values()
            ->all();
    }

    /**
     * Get the metric families of the workload of each queue.
     *
     * @param  array<int, array{labels: array<string, string>, length: int, oldest: float|null, processes: int, paused: bool, wait: float}>  $workload
     * @return array<int, array{name: string, type: string, help: string, samples: array}>
     */
    protected function workloadFamilies(array $workload)
    {
        $samples = fn ($key) => collect($workload)
            ->reject(fn ($queue) => is_null($queue[$key]))
            ->map(fn ($queue) => [$queue['labels'], $queue[$key]])
            ->values()
            ->all();

        return [
            $this->gauge('queue_length', 'Jobs ready to be processed on the queue.', $samples('length')),
            $this->gauge('queue_oldest_pending_seconds', 'Seconds the oldest ready job on the queue has waited.', $samples('oldest')),
            $this->gauge('queue_processes', 'Worker processes of the group the queue is worked in, shared by its queues.', $samples('processes')),
            $this->gauge('queue_paused', 'Whether the queue is paused.', $samples('paused')),
            $this->gauge('queue_time_to_clear_seconds', 'Estimated seconds to clear the queue and the queues before it in its group.', $samples('wait')),
        ];
    }

    /**
     * Get the metric families of the jobs by status.
     *
     * Reserved and delayed jobs are counted on the queues being worked, when the queue can count them.
     *
     * @param  array<int, array{labels: array<string, string>}>  $workload
     * @return array<int, array{name: string, type: string, help: string, samples: array}>
     */
    protected function jobFamilies(array $workload)
    {
        $queues = collect($workload)->map(fn ($queue) => [$queue['labels']['connection'], $queue['labels']['queue']])->unique();

        $count = function ($method) use ($queues) {
            $counts = $queues->map(function ($queue) use ($method) {
                $connection = $this->queue->connection($queue[0]);

                return method_exists($connection, $method) ? (int) $connection->{$method}($queue[1]) : null;
            });

            return $counts->contains(fn ($count) => is_null($count)) ? null : $counts->sum();
        };

        $statuses = [
            'pending' => $this->jobs->countPending(),
            'reserved' => $count('reservedSize'),
            'delayed' => $count('delayedSize'),
            'completed' => $this->jobs->countCompleted(),
            'failed' => $this->jobs->countFailed(),
            'silenced' => $this->jobs->countSilenced(),
        ];

        return [
            $this->gauge('jobs', 'Jobs by status: pending, completed, failed and silenced as listed by Horizon, reserved and delayed on the queues being worked.', collect($statuses)
                ->reject(fn ($count) => is_null($count))
                ->map(fn ($count, $status) => [['status' => $status], (int) $count])
                ->values()
                ->all()),
            $this->gauge('recent_jobs', 'Jobs listed as recent by Horizon.', [[[], (int) $this->jobs->countRecent()]]),
            $this->gauge('recent_failed_jobs', 'Jobs listed as recently failed by Horizon.', [[[], (int) $this->jobs->countRecentlyFailed()]]),
        ];
    }

    /**
     * Get the metric family of the failure groups by state, unless failure groups are disabled.
     *
     * @return array<int, array{name: string, type: string, help: string, samples: array}>
     */
    protected function failureGroupFamilies()
    {
        if (! config('horizon.failure_groups.enabled', true)) {
            return [];
        }

        $counts = app(FailureGroupRepository::class)->counts();

        return [
            $this->gauge('failure_groups', 'Groups of failed jobs that failed the same way, by state: open or resolved.', [
                [['state' => 'open'], (int) $counts['open']],
                [['state' => 'resolved'], (int) $counts['resolved']],
            ]),
        ];
    }

    /**
     * Get the metric families of the supervisors.
     *
     * @param  \Illuminate\Support\Collection  $supervisors
     * @param  bool  $insights
     * @return array<int, array{name: string, type: string, help: string, samples: array}>
     */
    protected function supervisorFamilies($supervisors, $insights)
    {
        $processes = $supervisors->flatMap(fn ($supervisor) => collect($supervisor->processes ?? [])->map(function ($count, $queue) use ($supervisor) {
            [$connection, $group] = array_pad(explode(':', $queue, 2), 2, '');

            return [['supervisor' => $supervisor->name, 'connection' => $connection, 'group' => $group], (int) $count];
        })->values())->all();

        return [
            $this->gauge('supervisor_processes', 'Worker processes of the supervisor for each group of queues.', $processes),
            $this->gauge('processes', 'Worker processes of all supervisors.', [[[], collect($processes)->sum(fn ($sample) => $sample[1])]]),
            $this->gauge('supervisor_start_time_seconds', 'Start time of the supervisor since the Unix epoch.', $this->recordSamples($supervisors, 'supervisor', 'started_at')),
            $this->gauge('supervisor_memory_bytes', 'Memory used by the supervisor.', $this->recordSamples($supervisors, 'supervisor', 'memory')),
            $this->gauge('supervisor_memory_limit_bytes', 'Memory limit of the supervisor.', $this->recordSamples($supervisors, 'supervisor', 'memory_limit')),
            $this->counter('worker_restarts_total', 'Workers the supervisor restarted, by reason.', $insights ? $this->restartSamples($supervisors) : []),
        ];
    }

    /**
     * Get the worker restarts of the given supervisors, since the first one recorded.
     *
     * @param  \Illuminate\Support\Collection  $supervisors
     * @return array<int, array{0: array<string, string>, 1: int}>
     */
    protected function restartSamples($supervisors)
    {
        $insights = app(InsightsRepository::class);

        if (! method_exists($insights, 'restartTotals')) {
            return [];
        }

        $totals = $insights->restartTotals($supervisors->pluck('name')->all());

        return $supervisors->flatMap(fn ($supervisor) => collect($totals[$supervisor->name] ?? [])
            ->sortBy(fn ($total) => $total['queue'].':'.$total['reason'])
            ->map(fn ($total) => [[
                'supervisor' => $supervisor->name,
                'connection' => (string) ($supervisor->options['connection'] ?? ''),
                'group' => $total['queue'],
                'reason' => $total['reason'],
            ], $total['count']])
            ->values()
        )->all();
    }

    /**
     * Get the metric families of the master supervisors.
     *
     * @param  \Illuminate\Support\Collection  $masters
     * @return array<int, array{name: string, type: string, help: string, samples: array}>
     */
    protected function masterFamilies($masters)
    {
        return [
            $this->gauge('master_supervisor_start_time_seconds', 'Start time of the master supervisor since the Unix epoch.', $this->recordSamples($masters, 'master', 'started_at')),
            $this->gauge('master_supervisor_memory_bytes', 'Memory used by the master supervisor.', $this->recordSamples($masters, 'master', 'memory')),
            $this->gauge('master_supervisor_memory_limit_bytes', 'Memory limit of the master supervisor.', $this->recordSamples($masters, 'master', 'memory_limit')),
            $this->gauge('master_supervisor_paused', 'Whether the master supervisor is paused.', $masters
                ->map(fn ($master) => [['master' => $master->name], $master->status === 'paused'])
                ->all()),
        ];
    }

    /**
     * Get the metric families of the Redis servers Horizon uses, from the latest Redis insight sample.
     *
     * The evicted keys are the server's own counter, which starts over when it restarts.
     *
     * @return array<int, array{name: string, type: string, help: string, samples: array}>
     */
    protected function redisFamilies()
    {
        $connections = RedisInsight\Sampler::enabled()
            ? collect(app(RedisInsightRepository::class)->latest()['connections'] ?? [])
                ->filter(fn ($connection) => ($connection['available'] ?? false) && is_array($connection['info'] ?? null))
                ->sortBy('name')
                ->values()
            : collect();

        $samples = fn ($field) => $connections
            ->reject(fn ($connection) => is_null($connection['info'][$field] ?? null))
            ->map(fn ($connection) => [['connection' => (string) $connection['name']], (int) $connection['info'][$field]])
            ->values()
            ->all();

        return [
            $this->gauge('redis_used_memory_bytes', 'Memory used by the Redis server.', $samples('used_memory')),
            $this->gauge('redis_maxmemory_bytes', 'Memory limit of the Redis server, 0 when it has none.', $samples('maxmemory')),
            $this->counter('redis_evicted_keys_total', 'Keys the Redis server evicted since it started.', $samples('evicted_keys')),
        ];
    }

    /**
     * Get the metric families of the sizes of the payloads pushed over the trends window.
     *
     * @return array<int, array{name: string, type: string, help: string, samples: array}>
     */
    protected function payloadFamilies()
    {
        $jobs = PayloadSizes::enabled()
            ? collect(app(PayloadSizeRepository::class)->sizes()['jobs'] ?? [])->sortBy('name')->values()
            : collect();

        return [
            $this->gauge('job_payload_bytes_max', 'Largest payload pushed for the job class over the trends window.', $jobs
                ->map(fn ($job) => [['job_class' => (string) $job['name']], (int) $job['max']])
                ->all()),
        ];
    }

    /**
     * Get a sample of the given field of each record that has it.
     *
     * @param  \Illuminate\Support\Collection  $records
     * @param  string  $label
     * @param  string  $field
     * @return array<int, array{0: array<string, string>, 1: int}>
     */
    protected function recordSamples($records, $label, $field)
    {
        return $records
            ->reject(fn ($record) => is_null($record->{$field} ?? null))
            ->map(fn ($record) => [[$label => $record->name], (int) $record->{$field}])
            ->values()
            ->all();
    }

    /**
     * Convert the given milliseconds to seconds.
     *
     * @param  float|int  $milliseconds
     * @return float
     */
    protected function seconds($milliseconds)
    {
        return round($milliseconds / 1000, 6);
    }

    /**
     * Create a counter metric family.
     *
     * @param  string  $name
     * @param  string  $help
     * @param  array<int, array{0: array<string, string>, 1: int|float|bool}>  $samples
     * @return array{name: string, type: string, help: string, samples: array}
     */
    protected function counter($name, $help, array $samples)
    {
        return $this->family('counter', $name, $help, $samples);
    }

    /**
     * Create a gauge metric family.
     *
     * @param  string  $name
     * @param  string  $help
     * @param  array<int, array{0: array<string, string>, 1: int|float|bool}>  $samples
     * @return array{name: string, type: string, help: string, samples: array}
     */
    protected function gauge($name, $help, array $samples)
    {
        return $this->family('gauge', $name, $help, $samples);
    }

    /**
     * Create a metric family with the configured prefix.
     *
     * @param  string  $type
     * @param  string  $name
     * @param  string  $help
     * @param  array<int, array{0: array<string, string>, 1: int|float|bool}>  $samples
     * @return array{name: string, type: string, help: string, samples: array}
     */
    protected function family($type, $name, $help, array $samples)
    {
        $prefix = preg_replace('/[^a-zA-Z0-9_:]/', '_', (string) config('horizon.prometheus.prefix', 'horizon'));

        return [
            'name' => $prefix === '' ? $name : $prefix.'_'.$name,
            'type' => $type,
            'help' => $help,
            'samples' => $samples,
        ];
    }

    /**
     * Render the given metric families in the Prometheus text format (version 0.0.4).
     *
     * Families without samples are left out.
     *
     * @param  array<int, array{name: string, type: string, help: string, samples: array}>  $families
     * @return string
     */
    protected function render(array $families)
    {
        $lines = [];

        foreach ($families as $family) {
            if (empty($family['samples'])) {
                continue;
            }

            $lines[] = '# HELP '.$family['name'].' '.strtr($family['help'], ['\\' => '\\\\', "\n" => '\\n']);
            $lines[] = '# TYPE '.$family['name'].' '.$family['type'];

            foreach ($family['samples'] as [$labels, $value]) {
                $lines[] = $family['name'].$this->labels($labels).' '.$this->value($value);
            }
        }

        return empty($lines) ? '' : implode("\n", $lines)."\n";
    }

    /**
     * Render the given labels, escaping backslashes, double quotes and line feeds in their values.
     *
     * @param  array<string, string>  $labels
     * @return string
     */
    protected function labels(array $labels)
    {
        if (empty($labels)) {
            return '';
        }

        return '{'.collect($labels)->map(fn ($value, $name) => $name.'="'.strtr((string) $value, [
            '\\' => '\\\\', '"' => '\\"', "\n" => '\\n',
        ]).'"')->implode(',').'}';
    }

    /**
     * Render the given sample value.
     *
     * @param  int|float|bool  $value
     * @return string
     */
    protected function value($value)
    {
        if (is_bool($value) || is_int($value)) {
            return (string) (int) $value;
        }

        return match (true) {
            is_nan($value) => 'NaN',
            is_infinite($value) => $value > 0 ? '+Inf' : '-Inf',
            floor($value) === $value && abs($value) < 1e15 => (string) (int) $value,
            default => sprintf('%.15g', $value),
        };
    }
}
