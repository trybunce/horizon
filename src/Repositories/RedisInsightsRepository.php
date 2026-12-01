<?php

namespace Laravel\Horizon\Repositories;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\LuaScripts;

class RedisInsightsRepository implements InsightsRepository
{
    use UsesClusterAwarePipeline, UsesTrendBuckets;

    /**
     * The Redis connection instance.
     *
     * @var \Illuminate\Contracts\Redis\Factory
     */
    public $redis;

    /**
     * Create a new repository instance.
     *
     * @param  \Illuminate\Contracts\Redis\Factory  $redis
     * @return void
     */
    public function __construct(RedisFactory $redis)
    {
        $this->redis = $redis;
    }

    /**
     * Record a sample of a supervisor and its workers in the current trend bucket.
     *
     * Worker memory is summed with a count of samples, worker CPU time with the wall time it
     * was used in, so both can be averaged. The memory of the supervisor itself is a peak.
     *
     * @param  string  $supervisor
     * @param  array{memory: int, limit: int|null, host: string, worker_memory: int|null, worker_cpu: float|null, wall: float|null, workers: array<string, int>}  $sample
     * @return void
     */
    public function recordSupervisorSample($supervisor, array $sample)
    {
        $updates = [
            ['add', $this->field('samples', $supervisor), 1],
            ['max', $this->field('peak', $supervisor), $sample['memory']],
            ['set', $this->field('host', $supervisor), $sample['host']],
        ];

        if (! is_null($sample['limit'] ?? null)) {
            $updates[] = ['set', $this->field('limit', $supervisor), $sample['limit']];
        }

        if (! is_null($sample['worker_memory'] ?? null)) {
            $updates[] = ['add', $this->field('worker_samples', $supervisor), 1];
            $updates[] = ['add', $this->field('worker_memory', $supervisor), $sample['worker_memory']];
        }

        if (! is_null($sample['worker_cpu'] ?? null) && ($sample['wall'] ?? 0) > 0) {
            $updates[] = ['add', $this->field('worker_cpu', $supervisor), $sample['worker_cpu']];
            $updates[] = ['add', $this->field('wall', $supervisor), $sample['wall']];
        }

        foreach ($sample['workers'] ?? [] as $queue => $count) {
            $updates[] = ['add', $this->field('workers', [$supervisor, (string) $queue]), $count];
        }

        $this->update('supervisors', $updates);
    }

    /**
     * Record a sample of a master supervisor in the current trend bucket.
     *
     * @param  string  $master
     * @param  array{memory: int, limit: int|null, host: string}  $sample
     * @return void
     */
    public function recordMasterSample($master, array $sample)
    {
        $updates = [
            ['max', $this->field('master_peak', $master), $sample['memory']],
            ['set', $this->field('master_host', $master), $sample['host']],
        ];

        if (! is_null($sample['limit'] ?? null)) {
            $updates[] = ['set', $this->field('master_limit', $master), $sample['limit']];
        }

        $this->update('supervisors', $updates);
    }

    /**
     * Get the average memory and cores used by the workers of the fleet and each supervisor.
     *
     * The fleet is the sum of its supervisors. Buckets without a sample are null.
     *
     * @return array{labels: array<int, int>, memory: array<int, int|null>, cpu: array<int, float|null>, supervisors: object}
     */
    public function workerResources()
    {
        [$labels, $buckets] = $this->read('supervisors');

        $supervisors = [];

        foreach ($buckets as $index => $bucket) {
            foreach ($bucket['samples'] ?? [] as $supervisor => $samples) {
                $workerSamples = (float) ($bucket['worker_samples'][$supervisor] ?? 0);
                $wall = (float) ($bucket['wall'][$supervisor] ?? 0);

                $supervisors[$supervisor]['memory'][$index] = $workerSamples > 0
                    ? (int) round($bucket['worker_memory'][$supervisor] / $workerSamples)
                    : null;

                $supervisors[$supervisor]['cpu'][$index] = $wall > 0
                    ? round($bucket['worker_cpu'][$supervisor] / $wall, 3)
                    : null;
            }
        }

        ksort($supervisors);

        $series = fn ($values) => array_map(fn ($index) => $values[$index] ?? null, array_keys($labels));

        $supervisors = array_map(fn ($supervisor) => [
            'memory' => $series($supervisor['memory']), 'cpu' => $series($supervisor['cpu']),
        ], $supervisors);

        return [
            'labels' => $labels,
            'memory' => $this->sumOf(array_column($supervisors, 'memory'), count($labels)),
            'cpu' => array_map(
                fn ($cores) => is_null($cores) ? null : round($cores, 3),
                $this->sumOf(array_column($supervisors, 'cpu'), count($labels))
            ),
            'supervisors' => (object) $supervisors,
        ];
    }

    /**
     * Get the peak memory of each supervisor and master and the average workers per queue.
     *
     * The host and limit are the latest known. Workers per queue are summed over the
     * supervisors, each averaged over its own samples, and are null in buckets without any.
     *
     * @return array{labels: array<int, int>, supervisors: array, masters: array, workers: object}
     */
    public function supervisorInsights()
    {
        [$labels, $buckets] = $this->read('supervisors');

        $workers = [];

        foreach ($buckets as $index => $bucket) {
            foreach ($bucket['workers'] ?? [] as $subject => $count) {
                [$supervisor, $queue] = json_decode($subject, true);

                if (($samples = (float) ($bucket['samples'][$supervisor] ?? 0)) > 0) {
                    $workers[$queue][$index] = ($workers[$queue][$index] ?? 0) + $count / $samples;
                }
            }
        }

        ksort($workers);

        $sampled = array_map(fn ($bucket) => ! empty($bucket['samples']), $buckets);

        return [
            'labels' => $labels,
            'supervisors' => $this->peaks($buckets, 'peak', 'host', 'limit'),
            'masters' => $this->peaks($buckets, 'master_peak', 'master_host', 'master_limit'),
            'workers' => (object) array_map(fn ($values) => array_map(
                fn ($index) => $sampled[$index] ? round($values[$index] ?? 0, 2) : null, array_keys($labels)
            ), $workers),
        ];
    }

    /**
     * Get the peak memory in each bucket of every process with the given measures.
     *
     * @param  array  $buckets
     * @param  string  $peak
     * @param  string  $host
     * @param  string  $limit
     * @return array<int, array{name: string, host: string|null, limit: int|null, memory: array<int, int|null>}>
     */
    protected function peaks(array $buckets, $peak, $host, $limit)
    {
        $processes = [];

        foreach ($buckets as $index => $bucket) {
            foreach ($bucket[$peak] ?? [] as $name => $memory) {
                $processes[$name]['memory'][$index] = (int) $memory;
                $processes[$name]['host'] = $bucket[$host][$name] ?? $processes[$name]['host'] ?? null;
                $processes[$name]['limit'] = isset($bucket[$limit][$name]) ? (int) $bucket[$limit][$name] : ($processes[$name]['limit'] ?? null);
            }
        }

        ksort($processes);

        return collect($processes)->map(fn ($process, $name) => [
            'name' => (string) $name,
            'host' => $process['host'],
            'limit' => $process['limit'],
            'memory' => array_map(fn ($index) => $process['memory'][$index] ?? null, array_keys($buckets)),
        ])->values()->all();
    }

    /**
     * Sum the given series bucket by bucket, leaving a bucket null when all of them are.
     *
     * @param  array<int, array<int, int|float|null>>  $series
     * @param  int  $length
     * @return array<int, int|float|null>
     */
    protected function sumOf(array $series, $length)
    {
        return array_map(function ($index) use ($series) {
            $values = array_filter(array_column($series, $index), fn ($value) => ! is_null($value));

            return $values ? array_sum($values) : null;
        }, range(0, $length - 1));
    }

    /**
     * Apply the given updates to the current bucket of the given series.
     *
     * @param  string  $series
     * @param  array<int, array{0: string, 1: string, 2: mixed}>  $updates
     * @return void
     */
    protected function update($series, array $updates)
    {
        $arguments = [];

        foreach ($updates as [$operation, $field, $value]) {
            array_push($arguments, $operation, $field, is_float($value) ? str_replace(',', '.', (string) $value) : (string) $value);
        }

        $this->connection()->eval(
            LuaScripts::updateInsights(), 1, 'insights:'.$series.':'.$this->bucket(),
            ($this->bucketsKept() + 1) * $this->interval(), ...$arguments
        );
    }

    /**
     * Read every kept bucket of the given series.
     *
     * Each bucket holds its values by measure and then by subject. A subject that is a list,
     * such as a supervisor and a queue, stays JSON encoded.
     *
     * @param  string  $series
     * @return array{0: array<int, int>, 1: array<int, array<string, array<string, string>>>}
     */
    protected function read($series)
    {
        $labels = $this->buckets();

        $hashes = array_values($this->pipeline(function ($pipe) use ($series, $labels) {
            foreach ($labels as $bucket) {
                $pipe->hgetall('insights:'.$series.':'.$bucket);
            }
        }));

        $buckets = array_map(function ($hash) {
            $bucket = [];

            foreach (is_array($hash) ? $hash : [] as $field => $value) {
                [$measure, $subject] = explode(':', $field, 2) + [1 => 'null'];

                $subject = json_decode($subject, true);

                $bucket[$measure][is_array($subject) ? json_encode($subject) : (string) $subject] = is_numeric($value) ? $value + 0 : $value;
            }

            return $bucket;
        }, $hashes);

        return [$labels, $buckets];
    }

    /**
     * Get the hash field of the given measure and subject.
     *
     * @param  string  $measure
     * @param  string|array  $subject
     * @return string
     */
    protected function field($measure, $subject)
    {
        return $measure.':'.json_encode($subject, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Get the Redis connection instance.
     *
     * @return \Illuminate\Redis\Connections\Connection
     */
    public function connection()
    {
        return $this->redis->connection('horizon');
    }
}
