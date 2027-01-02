<?php

namespace Laravel\Horizon\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Laravel\Horizon\Alerts\AlertManager;
use Laravel\Horizon\Contracts\CountsFailedJobsByQueue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\ListsJobsByState;
use Laravel\Horizon\Contracts\PayloadSizeRepository;
use Laravel\Horizon\Contracts\RecordsPushedQueues;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\JobSearch;
use Laravel\Horizon\LuaScripts;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\PayloadSizes;

class RedisJobRepository implements CountsFailedJobsByQueue, JobRepository, ListsJobsByState, RecordsPushedQueues
{
    use UsesClusterAwarePipeline;

    /**
     * The Redis connection instance.
     *
     * @var \Illuminate\Contracts\Redis\Factory
     */
    public $redis;

    /**
     * The keys stored on the job hashes.
     *
     * @var array
     */
    public $keys = [
        'id', 'connection', 'queue', 'name', 'status', 'payload',
        'exception', 'context', 'failed_at', 'completed_at', 'retried_by',
        'reserved_at', 'delay', 'available_at', 'delay_type', 'pid', 'host',
        'previous_attempts', 'arguments',
    ];

    /**
     * The number of minutes until recently failed jobs should be purged.
     *
     * @var int
     */
    public $recentFailedJobExpires;

    /**
     * The number of minutes until recent jobs should be purged.
     *
     * @var int
     */
    public $recentJobExpires;

    /**
     * The number of minutes until pending jobs should be purged.
     *
     * @var int
     */
    public $pendingJobExpires;

    /**
     * The number of minutes until completed and silenced jobs should be purged.
     *
     * @var int
     */
    public $completedJobExpires;

    /**
     * The number of minutes until failed jobs should be purged.
     *
     * @var int
     */
    public $failedJobExpires;

    /**
     * The number of minutes until monitored jobs should be purged.
     *
     * @var int
     */
    public $monitoredJobExpires;

    /**
     * The number of minutes until reserved jobs that never finished should be purged.
     *
     * @var int
     */
    public $reservedJobExpires;

    /**
     * The number of minutes after their available time until delayed jobs should be purged.
     *
     * @var int
     */
    public $delayedJobExpires;

    /**
     * The number of minutes stopped jobs are refused when they are processed again.
     *
     * @var int
     */
    public $stoppedJobExpires;

    /**
     * Create a new repository instance.
     *
     * @param  \Illuminate\Contracts\Redis\Factory  $redis
     * @return void
     */
    public function __construct(RedisFactory $redis)
    {
        $this->redis = $redis;
        $this->recentJobExpires = (int) config('horizon.trim.recent', 60);
        $this->pendingJobExpires = (int) config('horizon.trim.pending', 60);
        $this->completedJobExpires = (int) config('horizon.trim.completed', 60);
        $this->failedJobExpires = (int) config('horizon.trim.failed', 10080);
        $this->recentFailedJobExpires = (int) config('horizon.trim.recent_failed', $this->failedJobExpires);
        $this->monitoredJobExpires = (int) config('horizon.trim.monitored', 10080);
        $this->reservedJobExpires = (int) config('horizon.trim.reserved', 10080);
        $this->delayedJobExpires = (int) config('horizon.trim.delayed', 10080);
        $this->stoppedJobExpires = (int) config('horizon.cancel_expires', 60);
    }

    /**
     * Get the next job ID that should be assigned.
     *
     * @return string
     */
    public function nextJobId()
    {
        return (string) $this->connection()->incr('job_id');
    }

    /**
     * Get the total count of recent jobs.
     *
     * @return int
     */
    public function totalRecent()
    {
        return $this->connection()->zcard('recent_jobs');
    }

    /**
     * Get the total count of failed jobs.
     *
     * @return int
     */
    public function totalFailed()
    {
        return $this->connection()->zcard('failed_jobs');
    }

    /**
     * Get a chunk of recent jobs.
     *
     * @param  string|null  $afterIndex
     * @return \Illuminate\Support\Collection
     */
    public function getRecent($afterIndex = null)
    {
        return $this->getJobsByType('recent_jobs', $afterIndex);
    }

    /**
     * Get a chunk of failed jobs.
     *
     * @param  string|null  $afterIndex
     * @return \Illuminate\Support\Collection
     */
    public function getFailed($afterIndex = null)
    {
        return $this->getJobsByType('failed_jobs', $afterIndex);
    }

    /**
     * Get a chunk of pending jobs.
     *
     * @param  string|null  $afterIndex
     * @return \Illuminate\Support\Collection
     */
    public function getPending($afterIndex = null)
    {
        return $this->getJobsByType('pending_jobs', $afterIndex);
    }

    /**
     * Get a chunk of completed jobs.
     *
     * @param  string|null  $afterIndex
     * @return \Illuminate\Support\Collection
     */
    public function getCompleted($afterIndex = null)
    {
        return $this->getJobsByType('completed_jobs', $afterIndex);
    }

    /**
     * Get a chunk of silenced jobs.
     *
     * @param  string|null  $afterIndex
     * @return \Illuminate\Support\Collection
     */
    public function getSilenced($afterIndex = null)
    {
        return $this->getJobsByType('silenced_jobs', $afterIndex);
    }

    /**
     * Get the count of recent jobs.
     *
     * @return int
     */
    public function countRecent()
    {
        return $this->countJobsByType('recent_jobs');
    }

    /**
     * Get the count of failed jobs.
     *
     * @return int
     */
    public function countFailed()
    {
        return $this->countJobsByType('failed_jobs');
    }

    /**
     * Get the count of pending jobs.
     *
     * @return int
     */
    public function countPending()
    {
        return $this->countJobsByType('pending_jobs');
    }

    /**
     * Get the count of completed jobs.
     *
     * @return int
     */
    public function countCompleted()
    {
        return $this->countJobsByType('completed_jobs');
    }

    /**
     * Get the count of silenced jobs.
     *
     * @return int
     */
    public function countSilenced()
    {
        return $this->countJobsByType('silenced_jobs');
    }

    /**
     * Get the count of the recently failed jobs.
     *
     * @return int
     */
    public function countRecentlyFailed()
    {
        return $this->countJobsByType('recent_failed_jobs');
    }

    /**
     * Get a chunk of reserved jobs, longest running first.
     *
     * @param  string|int|null  $afterIndex
     * @param  array  $filters
     * @return \Illuminate\Support\Collection
     */
    public function getReserved($afterIndex = null, array $filters = [])
    {
        return $this->getFiltered('reserved', $afterIndex, $filters);
    }

    /**
     * Get a chunk of delayed jobs, soonest available first.
     *
     * @param  string|null  $type  "scheduled", "retry" or null for both
     * @param  string|int|null  $afterIndex
     * @param  array  $filters
     * @return \Illuminate\Support\Collection
     */
    public function getDelayed($type = null, $afterIndex = null, array $filters = [])
    {
        if (in_array($type, ['scheduled', 'retry'], true)) {
            $filters['delay_type'] = $type;
        }

        return $this->getFiltered('delayed', $afterIndex, $filters);
    }

    /**
     * Get a chunk of the jobs waiting on the given queue, in the order they will be processed.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  string|int|null  $afterIndex
     * @param  array  $filters
     * @return \Illuminate\Support\Collection
     */
    public function getPendingForQueue($connection, $queue, $afterIndex = null, array $filters = [])
    {
        $queues = app(QueueFactory::class)->connection($connection);

        return $this->paginateMatching(function ($start, $stop) use ($queues, $connection, $queue) {
            return $this->withStoredArguments(array_map(
                fn ($payload) => $this->jobFromPayload($connection, $queue, $payload),
                $queues->readyPayloads($queue, $start, $stop)
            ));
        }, $filters, $afterIndex);
    }

    /**
     * Get a chunk of the jobs of the given type that match the given filters.
     *
     * @param  string  $type  "reserved", "delayed", "pending", "completed", "silenced" or "failed"
     * @param  string|int|null  $afterIndex
     * @param  array  $filters  "name", "queue", "tag" and / or "delay_type"
     * @return \Illuminate\Support\Collection
     *
     * @throws \InvalidArgumentException
     */
    public function getFiltered($type, $afterIndex = null, array $filters = [])
    {
        if (! in_array($type, ['reserved', 'delayed', 'pending', 'completed', 'silenced', 'failed'], true)) {
            throw new InvalidArgumentException("Unable to filter jobs of type [{$type}].");
        }

        return $this->getMatchingJobs($type.'_jobs', $filters, $afterIndex);
    }

    /**
     * Get the number of reserved jobs.
     *
     * @return int
     */
    public function countReserved()
    {
        return $this->connection()->zcard('reserved_jobs');
    }

    /**
     * Get the number of delayed jobs.
     *
     * @return int
     */
    public function countDelayed()
    {
        return $this->connection()->zcard('delayed_jobs');
    }

    /**
     * Get the number of failed jobs for the given connection and queue.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return int
     */
    public function countFailedForQueue($connection, $queue)
    {
        return $this->connection()->zcount(
            $this->failedQueueKey($connection, $queue),
            '-inf',
            CarbonImmutable::now()->subMinutes($this->failedJobExpires)->getTimestamp() * -1
        );
    }

    /**
     * Get a chunk of the jobs in the given sorted set that match the given filters.
     *
     * @param  string  $key
     * @param  array  $filters
     * @param  string|int|null  $afterIndex
     * @return \Illuminate\Support\Collection
     */
    protected function getMatchingJobs($key, array $filters, $afterIndex)
    {
        return $this->paginateMatching(function ($start, $stop) use ($key) {
            if (empty($ids = $this->connection()->zrange($key, $start, $stop))) {
                return [];
            }

            $records = $this->pipeline(function ($pipe) use ($ids) {
                foreach ($ids as $id) {
                    $pipe->hmget($id, $this->keys);
                }
            });

            return array_map(function ($record) {
                $record = is_array($record) ? array_values($record) : null;

                return $record && $record[0] !== null && $record[0] !== false
                    ? (object) array_combine($this->keys, $record)
                    : null;
            }, array_values($records));
        }, $filters, $afterIndex);
    }

    /**
     * Collect a page of jobs that match the given filters, indexed by their position in the source.
     *
     * @param  callable(int, int): array  $chunk
     * @param  array  $filters
     * @param  string|int|null  $afterIndex
     * @return \Illuminate\Support\Collection
     */
    protected function paginateMatching(callable $chunk, array $filters, $afterIndex)
    {
        $index = max(-1, (int) ($afterIndex ?? -1)) + 1;
        $size = empty($filters) ? 50 : 200;
        $jobs = [];

        if (isset($filters['name'])) {
            $filters['name'] = new JobSearch($filters['name']);
        }

        while (count($jobs) < 50 && ! empty($entries = $chunk($index, $index + $size - 1))) {
            foreach ($entries as $job) {
                if ($job && $this->matchesFilters($job, $filters)) {
                    $job->index = $index;

                    $jobs[] = $job;
                }

                $index++;

                if (count($jobs) === 50) {
                    break;
                }
            }
        }

        return collect($jobs);
    }

    /**
     * Determine if the given job matches the given filters.
     *
     * @param  object  $job
     * @param  array{queue?: string, name?: \Laravel\Horizon\JobSearch, delay_type?: string, tag?: string}  $filters
     * @return bool
     */
    protected function matchesFilters($job, array $filters)
    {
        if (isset($filters['queue']) && $job->queue !== $filters['queue']) {
            return false;
        }

        if (isset($filters['name']) &&
            ! $filters['name']->matches((string) $job->name, json_decode($job->arguments ?? 'null', true))) {
            return false;
        }

        if (isset($filters['delay_type']) && $job->delay_type !== $filters['delay_type']) {
            return false;
        }

        if (isset($filters['tag']) &&
            ! in_array($filters['tag'], (array) (json_decode((string) $job->payload, true)['tags'] ?? []), true)) {
            return false;
        }

        return true;
    }

    /**
     * Create a job record from a raw queue payload.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  string  $payload
     * @return object|null
     */
    protected function jobFromPayload($connection, $queue, $payload)
    {
        if (! is_array($decoded = json_decode($payload, true))) {
            return null;
        }

        return (object) array_merge(array_fill_keys($this->keys, null), [
            'id' => $decoded['id'] ?? $decoded['uuid'] ?? null,
            'connection' => $connection,
            'queue' => $queue,
            'name' => $decoded['displayName'] ?? null,
            'status' => 'pending',
            'payload' => $payload,
        ]);
    }

    /**
     * Add the arguments stored with each job to the given job records built from raw payloads.
     *
     * @param  array<int, object|null>  $jobs
     * @return array<int, object|null>
     */
    protected function withStoredArguments(array $jobs)
    {
        $records = array_values(array_filter($jobs, fn ($job) => $job && is_string($job->id)));

        $arguments = $this->storedArguments(array_map(fn ($job) => $job->id, $records));

        foreach ($records as $job) {
            $job->arguments = $arguments[$job->id] ?? null;
        }

        return $jobs;
    }

    /**
     * Get the JSON encoded arguments stored with the given jobs, keyed by job ID.
     *
     * @param  array<int, string>  $ids
     * @return array<string, string|null>
     */
    public function storedArguments(array $ids)
    {
        if (empty($ids = array_values(array_unique($ids)))) {
            return [];
        }

        $arguments = array_values($this->pipeline(function ($pipe) use ($ids) {
            foreach ($ids as $id) {
                $pipe->hget($id, 'arguments');
            }
        }));

        return array_combine($ids, array_map(fn ($value) => is_string($value) ? $value : null, array_pad($arguments, count($ids), null)));
    }

    /**
     * Get a chunk of jobs from the given type set.
     *
     * @param  string  $type
     * @param  string  $afterIndex
     * @return \Illuminate\Support\Collection
     */
    protected function getJobsByType($type, $afterIndex)
    {
        $afterIndex = $afterIndex === null ? -1 : $afterIndex;

        return $this->getJobs($this->connection()->zrange(
            $type, $afterIndex + 1, $afterIndex + 50
        ), $afterIndex + 1);
    }

    /**
     * Get the number of jobs in a given type set.
     *
     * @param  string  $type
     * @return int
     */
    protected function countJobsByType($type)
    {
        $minutes = $this->minutesForType($type);

        return $this->connection()->zcount(
            $type, '-inf', CarbonImmutable::now()->subMinutes($minutes)->getTimestamp() * -1
        );
    }

    /**
     * Get the number of minutes to count for a given type set.
     *
     * @param  string  $type
     * @return int
     */
    protected function minutesForType($type)
    {
        return match ($type) {
            'failed_jobs' => $this->failedJobExpires,
            'recent_failed_jobs' => $this->recentFailedJobExpires,
            'pending_jobs' => $this->pendingJobExpires,
            'completed_jobs' => $this->completedJobExpires,
            'silenced_jobs' => $this->completedJobExpires,
            default => $this->recentJobExpires,
        };
    }

    /**
     * Retrieve the jobs with the given IDs.
     *
     * @param  array  $ids
     * @param  mixed  $indexFrom
     * @return \Illuminate\Support\Collection
     */
    public function getJobs(array $ids, $indexFrom = 0)
    {
        $jobs = $this->pipeline(function ($pipe) use ($ids) {
            foreach ($ids as $id) {
                $pipe->hmget($id, $this->keys);
            }
        });

        return $this->indexJobs(collect($jobs)->filter(function ($job) {
            $job = is_array($job) ? array_values($job) : null;

            return is_array($job) && $job[0] !== null && $job[0] !== false;
        })->values(), $indexFrom);
    }

    /**
     * Index the given jobs from the given index.
     *
     * @param  \Illuminate\Support\Collection  $jobs
     * @param  int  $indexFrom
     * @return \Illuminate\Support\Collection
     */
    protected function indexJobs($jobs, $indexFrom)
    {
        return $jobs->map(function ($job) use (&$indexFrom) {
            $job = (object) array_combine($this->keys, $job);

            $job->index = $indexFrom;

            $indexFrom++;

            return $job;
        });
    }

    /**
     * Insert the job into storage.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @param  array|null  $arguments
     * @return void
     */
    public function pushed($connection, $queue, JobPayload $payload, $arguments = null)
    {
        $this->pipeline(function ($pipe) use ($connection, $queue, $payload, $arguments) {
            $this->storeJobReference($pipe, 'recent_jobs', $payload);
            $this->storeJobReference($pipe, 'pending_jobs', $payload);

            $time = str_replace(',', '.', microtime(true));

            $pipe->hmset($payload->id(), [
                'id' => $payload->id(),
                'connection' => $connection,
                'queue' => $queue,
                'name' => $payload->decoded['displayName'],
                'status' => 'pending',
                'payload' => $payload->value,
                'created_at' => $time,
                'updated_at' => $time,
            ] + (is_null($arguments) ? [] : ['arguments' => json_encode($arguments)]));

            $pipe->expireat(
                $payload->id(), CarbonImmutable::now()->addMinutes($this->pendingJobExpires)->getTimestamp()
            );

            if (AlertManager::recordsPushedQueues()) {
                $pipe->zadd('alerts:pushed', CarbonImmutable::now()->getTimestamp(), json_encode([
                    $connection, $queue, $payload->decoded['displayName'] ?? null,
                ]));
            }

            if (PayloadSizes::shouldRecord()) {
                $this->recordPayloadSize($pipe, $connection, $queue, $payload);
            }
        });
    }

    /**
     * Add the recording of the pushed payload's size to the given pipeline.
     *
     * @param  mixed  $pipe
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return void
     */
    protected function recordPayloadSize($pipe, $connection, $queue, JobPayload $payload)
    {
        $sizes = app(PayloadSizeRepository::class);

        if (method_exists($sizes, 'recordOn')) {
            $sizes->recordOn($pipe, $connection, $queue, $payload->displayName() ?? 'Unknown', strlen($payload->value), $payload->id());
        }
    }

    /**
     * Get the queues jobs were pushed to since the given time, keyed by "connection:queue", with the job classes pushed.
     *
     * Queues no job was pushed to for a day are forgotten.
     *
     * @param  int  $since
     * @return array<string, array<int, string>>
     */
    public function pushedQueues($since)
    {
        $this->connection()->zremrangebyscore('alerts:pushed', '-inf', '('.(CarbonImmutable::now()->getTimestamp() - 86400));

        $queues = [];

        foreach ($this->connection()->zrangebyscore('alerts:pushed', (int) $since, '+inf') ?: [] as $member) {
            [$connection, $queue, $job] = array_pad((array) json_decode($member, true), 3, null);

            if (is_string($connection) && is_string($queue)) {
                $queues[$connection.':'.$queue] ??= [];

                if (is_string($job) && ! in_array($job, $queues[$connection.':'.$queue], true)) {
                    $queues[$connection.':'.$queue][] = $job;
                }
            }
        }

        ksort($queues);

        return $queues;
    }

    /**
     * Mark the job as reserved.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return void
     */
    public function reserved($connection, $queue, JobPayload $payload)
    {
        $time = str_replace(',', '.', microtime(true));

        $this->pipeline(function ($pipe) use ($connection, $queue, $payload, $time) {
            $pipe->zadd('reserved_jobs', $time, $payload->id());
            $this->removeJobReference($pipe, 'delayed_jobs', $payload);

            $pipe->hmset(
                $payload->id(), [
                    'id' => $payload->id(),
                    'connection' => $connection,
                    'queue' => $queue,
                    'name' => $payload->decoded['displayName'],
                    'status' => 'reserved',
                    'payload' => $payload->value,
                    'updated_at' => $time,
                    'reserved_at' => $time,
                    'delay' => 0,
                    'pid' => getmypid(),
                    'host' => MasterSupervisor::basename(),
                ]
            );

            $pipe->expireat(
                $payload->id(), CarbonImmutable::now()->addMinutes($this->reservedJobExpires)->getTimestamp()
            );
        });
    }

    /**
     * Mark the job as delayed until its delay has passed.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @param  int  $delay
     * @return void
     */
    public function delayed($connection, $queue, JobPayload $payload, $delay)
    {
        $this->pipeline(function ($pipe) use ($payload, $delay) {
            $this->storeDelayedReference($pipe, $payload, $delay);
        });
    }

    /**
     * Record the new time the given delayed job becomes available.
     *
     * @param  string  $id
     * @param  int  $availableAt
     * @return void
     */
    public function rescheduled($id, $availableAt)
    {
        $availableAt = CarbonImmutable::createFromTimestamp((int) $availableAt);

        $this->pipeline(function ($pipe) use ($id, $availableAt) {
            $pipe->zadd('delayed_jobs', $availableAt->getTimestamp(), $id);

            $pipe->hmset($id, [
                'delay' => max(1, $availableAt->getTimestamp() - CarbonImmutable::now()->getTimestamp()),
                'available_at' => $availableAt->getTimestamp(),
                'updated_at' => str_replace(',', '.', microtime(true)),
            ]);

            $pipe->expireat($id, $availableAt->addMinutes($this->delayedJobExpires)->getTimestamp());
        });
    }

    /**
     * Record the failure of an attempt that will be retried.
     *
     * @param  string  $id
     * @param  array  $attempt
     * @param  int  $limit
     * @return void
     */
    public function recordAttempt($id, array $attempt, $limit)
    {
        $attempts = json_decode($this->connection()->hget($id, 'previous_attempts') ?: '[]', true);

        $attempts[] = $attempt;

        $this->connection()->hset($id, 'previous_attempts', json_encode(array_slice($attempts, -$limit)));
    }

    /**
     * Count a worker that died while it ran the given job.
     *
     * @param  string  $id
     * @return void
     */
    public function countLostWorker($id)
    {
        $this->connection()->hincrby($id, 'lost_workers', 1);
    }

    /**
     * Get the number of workers that died while they ran the given job.
     *
     * @param  string  $id
     * @return int
     */
    public function lostWorkers($id)
    {
        return (int) $this->connection()->hget($id, 'lost_workers');
    }

    /**
     * Mark the job as released / pending.
     *
     * The job is already back on its queue, so another worker may have reserved it since. It is left
     * alone then.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @param  int  $delay
     * @return void
     */
    public function released($connection, $queue, JobPayload $payload, $delay = 0)
    {
        $isMarked = $this->connection()->eval(
            LuaScripts::updateReleasedJob(),
            2,
            $payload->id(),
            'reserved_jobs',
            $payload->id(),
            $payload->value,
            str_replace(',', '.', microtime(true)),
            $delay,
            CarbonImmutable::now()->addMinutes($this->pendingJobExpires)->getTimestamp()
        );

        if ($isMarked && $delay > 0) {
            $this->delayed($connection, $queue, $payload, $delay);
        }
    }

    /**
     * Mark the job as completed and monitored.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return void
     */
    public function remember($connection, $queue, JobPayload $payload)
    {
        $this->pipeline(function ($pipe) use ($connection, $queue, $payload) {
            $this->storeJobReference($pipe, 'monitored_jobs', $payload);

            $pipe->hmset(
                $payload->id(), [
                    'id' => $payload->id(),
                    'connection' => $connection,
                    'queue' => $queue,
                    'name' => $payload->decoded['displayName'],
                    'status' => 'completed',
                    'payload' => $payload->value,
                    'completed_at' => str_replace(',', '.', microtime(true)),
                ]
            );

            $pipe->expireat(
                $payload->id(), CarbonImmutable::now()->addMinutes($this->monitoredJobExpires)->getTimestamp()
            );
        });
    }

    /**
     * Mark the given jobs as released / pending.
     *
     * The jobs are already on their queue, so another worker may have reserved some of them since.
     * Those are left alone.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Illuminate\Support\Collection  $payloads
     * @return void
     */
    public function migrated($connection, $queue, Collection $payloads)
    {
        foreach ($payloads->chunk(100) as $chunk) {
            $ids = $chunk->map(fn ($payload) => $payload->id())->all();

            $this->connection()->eval(
                LuaScripts::updateMigratedJobs(),
                count($ids) + 1,
                'delayed_jobs',
                ...$ids,
                ...[
                    str_replace(',', '.', microtime(true)),
                    ...$ids,
                    ...$chunk->map(fn ($payload) => $payload->value)->all(),
                ]
            );
        }
    }

    /**
     * Mark the given jobs, whose expired reservation was put back on the queue, as pending.
     *
     * A worker that dies while running a job never reports it as finished, so the job would stay
     * in progress until it is trimmed. A job reserved again since it was put back is left alone.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Illuminate\Support\Collection  $payloads
     * @param  float|null  $migratedAt
     * @return int
     */
    public function migratedFromReserved($connection, $queue, Collection $payloads, $migratedAt = null)
    {
        $payloads = $payloads->filter(fn ($payload) => is_string($payload->decoded['uuid'] ?? $payload->decoded['id'] ?? null))
            ->unique(fn ($payload) => $payload->id())
            ->values();

        if ($payloads->isEmpty()) {
            return 0;
        }

        $ids = $payloads->map(fn ($payload) => $payload->id())->all();

        return (int) $this->connection()->eval(
            LuaScripts::clearExpiredReservations(),
            count($ids) + 1,
            'reserved_jobs',
            ...$ids,
            ...[
                str_replace(',', '.', (string) ($migratedAt ?? microtime(true))),
                str_replace(',', '.', microtime(true)),
                ...$ids,
                ...$payloads->map(fn ($payload) => $payload->value)->all(),
            ]
        );
    }

    /**
     * Remove the given stale jobs from the jobs in progress and mark them as pending.
     *
     * Only Horizon's own records are changed. A job that finished or was reserved again since it
     * was found to be stale is left alone.
     *
     * @param  iterable<int, object>  $jobs  The job records, with the time they were reserved
     * @return int
     */
    public function clearReserved($jobs)
    {
        $jobs = collect($jobs)
            ->filter(fn ($job) => is_string($job->id ?? null) && $job->id !== '' && is_string($job->reserved_at ?? null))
            ->unique('id')
            ->values();

        $cleared = 0;

        foreach ($jobs->chunk(100) as $chunk) {
            $ids = $chunk->pluck('id')->values()->all();

            $cleared += (int) $this->connection()->eval(
                LuaScripts::clearStaleReservations(),
                count($ids) + 1,
                'reserved_jobs',
                ...$ids,
                ...[
                    str_replace(',', '.', microtime(true)),
                    ...$ids,
                    ...$chunk->pluck('reserved_at')->values()->all(),
                ]
            );
        }

        return $cleared;
    }

    /**
     * Point the records of the given jobs at the queue they were moved to.
     *
     * Like a push, the move is noted for the checks that look for queues no supervisor works.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Illuminate\Support\Collection  $payloads
     * @return void
     */
    public function moved($connection, $queue, Collection $payloads)
    {
        if (AlertManager::recordsPushedQueues() && $payloads->isNotEmpty()) {
            $this->pipeline(function ($pipe) use ($connection, $queue, $payloads) {
                foreach ($payloads->map(fn ($payload) => $payload->decoded['displayName'] ?? null)->unique() as $name) {
                    $pipe->zadd('alerts:pushed', CarbonImmutable::now()->getTimestamp(), json_encode([$connection, $queue, $name]));
                }
            });
        }

        $ids = $payloads
            ->map(fn ($payload) => $payload->decoded['uuid'] ?? $payload->decoded['id'] ?? null)
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->unique()
            ->values()
            ->all();

        if (empty($ids)) {
            return;
        }

        $this->connection()->eval(
            LuaScripts::updateMovedJobs(), count($ids), ...array_merge($ids, [$connection, $queue, str_replace(',', '.', microtime(true))])
        );
    }

    /**
     * Handle the storage of a completed job.
     *
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @param  bool  $failed
     * @param  bool  $silenced
     * @return void
     */
    public function completed(JobPayload $payload, $failed = false, $silenced = false)
    {
        if ($payload->isRetry()) {
            $this->updateRetryInformationOnParent($payload, $failed);
        }

        $this->pipeline(function ($pipe) use ($payload, $silenced) {
            $this->storeJobReference($pipe, $silenced ? 'silenced_jobs' : 'completed_jobs', $payload);
            $this->removeJobReference($pipe, 'pending_jobs', $payload);
            $this->removeJobReference($pipe, 'reserved_jobs', $payload);
            $this->removeJobReference($pipe, 'delayed_jobs', $payload);

            $pipe->hmset(
                $payload->id(), [
                    'status' => 'completed',
                    'completed_at' => str_replace(',', '.', microtime(true)),
                ]
            );

            $pipe->expireat($payload->id(), CarbonImmutable::now()->addMinutes($this->completedJobExpires)->getTimestamp());
        });
    }

    /**
     * Update the retry status of a job's parent.
     *
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @param  bool  $failed
     * @return void
     */
    protected function updateRetryInformationOnParent(JobPayload $payload, $failed)
    {
        if ($retries = $this->connection()->hget($payload->retryOf(), 'retried_by')) {
            $retries = $this->updateRetryStatus(
                $payload, json_decode($retries, true), $failed
            );

            $this->connection()->hset(
                $payload->retryOf(), 'retried_by', json_encode($retries)
            );
        }
    }

    /**
     * Update the retry status of a job in a retry array.
     *
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @param  array  $retries
     * @param  bool  $failed
     * @return array
     */
    protected function updateRetryStatus(JobPayload $payload, $retries, $failed)
    {
        return collect($retries)
            ->map(function ($retry) use ($payload, $failed) {
                return $retry['id'] === $payload->id()
                    ? Arr::set($retry, 'status', $failed ? 'failed' : 'completed')
                    : $retry;
            })
            ->all();
    }

    /**
     * Delete the given monitored jobs by IDs.
     *
     * @param  array  $ids
     * @return void
     */
    public function deleteMonitored(array $ids)
    {
        $this->pipeline(function ($pipe) use ($ids) {
            foreach ($ids as $id) {
                $pipe->expireat($id, CarbonImmutable::now()->addDays(7)->getTimestamp());
            }
        });
    }

    /**
     * Trim the recent job list.
     *
     * @return void
     */
    public function trimRecentJobs()
    {
        $this->pipeline(function ($pipe) {
            $pipe->zremrangebyscore(
                'recent_jobs',
                CarbonImmutable::now()->subMinutes($this->recentJobExpires)->getTimestamp() * -1,
                '+inf'
            );

            $pipe->zremrangebyscore(
                'recent_failed_jobs',
                CarbonImmutable::now()->subMinutes($this->recentFailedJobExpires)->getTimestamp() * -1,
                '+inf'
            );

            $pipe->zremrangebyscore(
                'pending_jobs',
                CarbonImmutable::now()->subMinutes($this->pendingJobExpires)->getTimestamp() * -1,
                '+inf'
            );

            $pipe->zremrangebyscore(
                'completed_jobs',
                CarbonImmutable::now()->subMinutes($this->completedJobExpires)->getTimestamp() * -1,
                '+inf'
            );

            $pipe->zremrangebyscore(
                'silenced_jobs',
                CarbonImmutable::now()->subMinutes($this->completedJobExpires)->getTimestamp() * -1,
                '+inf'
            );

            $pipe->zremrangebyscore(
                'reserved_jobs',
                '-inf',
                CarbonImmutable::now()->subMinutes($this->reservedJobExpires)->getTimestamp()
            );

            $pipe->zremrangebyscore(
                'delayed_jobs',
                '-inf',
                CarbonImmutable::now()->subMinutes($this->delayedJobExpires)->getTimestamp()
            );
        });
    }

    /**
     * Trim the failed job list.
     *
     * @return void
     */
    public function trimFailedJobs()
    {
        $this->connection()->zremrangebyscore(
            'failed_jobs', CarbonImmutable::now()->subMinutes($this->failedJobExpires)->getTimestamp() * -1, '+inf'
        );
    }

    /**
     * Trim the monitored job list.
     *
     * @return void
     */
    public function trimMonitoredJobs()
    {
        $this->connection()->zremrangebyscore(
            'monitored_jobs', CarbonImmutable::now()->subMinutes($this->monitoredJobExpires)->getTimestamp() * -1, '+inf'
        );
    }

    /**
     * Find a failed job by ID.
     *
     * @param  string  $id
     * @return \stdClass|null
     */
    public function findFailed($id)
    {
        $attributes = $this->connection()->hmget(
            $id, $this->keys
        );

        $job = is_array($attributes) && $attributes[0] !== null ? (object) array_combine($this->keys, $attributes) : null;

        if ($job && $job->status !== 'failed') {
            return;
        }

        return $job;
    }

    /**
     * Mark the job as failed.
     *
     * @param  \Exception  $exception
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return void
     */
    public function failed($exception, $connection, $queue, JobPayload $payload)
    {
        $this->pipeline(function ($pipe) use ($exception, $connection, $queue, $payload) {
            $this->storeJobReference($pipe, 'failed_jobs', $payload);
            $this->storeJobReference($pipe, 'recent_failed_jobs', $payload);
            $this->removeJobReference($pipe, 'pending_jobs', $payload);
            $this->removeJobReference($pipe, 'completed_jobs', $payload);
            $this->removeJobReference($pipe, 'silenced_jobs', $payload);
            $this->removeJobReference($pipe, 'reserved_jobs', $payload);
            $this->removeJobReference($pipe, 'delayed_jobs', $payload);
            $this->storeFailedQueueReference($pipe, $connection, $queue, $payload);

            $pipe->hmset(
                $payload->id(), [
                    'id' => $payload->id(),
                    'connection' => $connection,
                    'queue' => $queue,
                    'name' => $payload->decoded['displayName'],
                    'status' => 'failed',
                    'payload' => $payload->value,
                    'exception' => (string) $exception,
                    'context' => method_exists($exception, 'context')
                        ? json_encode($exception->context())
                        : null,
                    'failed_at' => str_replace(',', '.', microtime(true)),
                ]
            );

            // The "queue:retry" command pushes the job again with the same ID, which then starts from zero...
            $pipe->hdel($payload->id(), 'lost_workers');

            $pipe->expireat(
                $payload->id(), CarbonImmutable::now()->addMinutes($this->failedJobExpires)->getTimestamp()
            );
        });
    }

    /**
     * Store the look-up references for a job.
     *
     * @param  mixed  $pipe
     * @param  string  $key
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return void
     */
    protected function storeJobReference($pipe, $key, JobPayload $payload)
    {
        $pipe->zadd($key, str_replace(',', '.', microtime(true) * -1), $payload->id());
    }

    /**
     * Remove the look-up references for a job.
     *
     * @param  mixed  $pipe
     * @param  string  $key
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return void
     */
    protected function removeJobReference($pipe, $key, JobPayload $payload)
    {
        $pipe->zrem($key, $payload->id());
    }

    /**
     * Store the failed job reference for the job's queue and trim the queue's expired references.
     *
     * @param  mixed  $pipe
     * @param  string  $connection
     * @param  string  $queue
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return void
     */
    protected function storeFailedQueueReference($pipe, $connection, $queue, JobPayload $payload)
    {
        $key = $this->failedQueueKey($connection, $queue);

        $this->storeJobReference($pipe, $key, $payload);

        $pipe->zremrangebyscore(
            $key, CarbonImmutable::now()->subMinutes($this->failedJobExpires)->getTimestamp() * -1, '+inf'
        );

        $pipe->expireat($key, CarbonImmutable::now()->addMinutes($this->failedJobExpires)->getTimestamp());
    }

    /**
     * Get the key of the failed job references for the given connection and queue.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return string
     */
    protected function failedQueueKey($connection, $queue)
    {
        return 'failed_jobs:'.$connection.':'.$queue;
    }

    /**
     * Store the delayed job reference and when the job becomes available.
     *
     * @param  mixed  $pipe
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @param  int  $delay
     * @return void
     */
    protected function storeDelayedReference($pipe, JobPayload $payload, $delay)
    {
        $availableAt = CarbonImmutable::now()->addSeconds((int) $delay);

        $pipe->zadd('delayed_jobs', $availableAt->getTimestamp(), $payload->id());

        $pipe->hmset(
            $payload->id(), [
                'delay' => $delay,
                'available_at' => $availableAt->getTimestamp(),
                'delay_type' => ($payload->decoded['attempts'] ?? 0) > 0 ? 'retry' : 'scheduled',
            ]
        );

        $pipe->expireat(
            $payload->id(), $availableAt->addMinutes($this->delayedJobExpires)->getTimestamp()
        );
    }

    /**
     * Store the retry job ID on the original job record.
     *
     * @param  string  $id
     * @param  string  $retryId
     * @return void
     */
    public function storeRetryReference($id, $retryId)
    {
        $retries = json_decode($this->connection()->hget($id, 'retried_by') ?: '[]');

        $retries[] = [
            'id' => $retryId,
            'status' => 'pending',
            'retried_at' => CarbonImmutable::now()->getTimestamp(),
        ];

        $this->connection()->hmset($id, ['retried_by' => json_encode($retries)]);
    }

    /**
     * Delete a failed job by ID.
     *
     * @param  string  $id
     * @return int
     */
    public function deleteFailed($id)
    {
        [$connection, $queue] = array_values($this->connection()->hmget($id, ['connection', 'queue']));

        if ($this->connection()->zrem('failed_jobs', $id) != 1) {
            return 0;
        }

        if ($queue) {
            $this->connection()->zrem($this->failedQueueKey($connection, $queue), $id);
        }

        return $this->connection()->del($id);
    }

    /**
     * Delete the records of a pending or delayed job that was removed from its queue.
     *
     * @param  string  $id
     * @return void
     */
    public function deleteWaiting($id)
    {
        $this->pipeline(function ($pipe) use ($id) {
            foreach (['recent_jobs', 'pending_jobs', 'delayed_jobs', 'reserved_jobs'] as $key) {
                $pipe->zrem($key, $id);
            }

            $pipe->del($id);
        });
    }

    /**
     * Remember that the given job was stopped, so it is failed if it is processed again.
     *
     * @param  string  $id
     * @return void
     */
    public function markAsStopped($id)
    {
        $this->connection()->setex('stopped_job:'.$id, max(1, $this->stoppedJobExpires) * 60, 1);
    }

    /**
     * Determine if the given job was stopped.
     *
     * @param  string  $id
     * @return bool
     */
    public function wasStopped($id)
    {
        return (bool) $this->connection()->exists('stopped_job:'.$id);
    }

    /**
     * Delete pending and reserved jobs for a queue.
     *
     * @param  string  $queue
     * @return int
     */
    public function purge($queue)
    {
        $count = 0;
        $cursor = 0;

        do {
            $result = $this->connection()->eval(
                LuaScripts::purge(),
                4,
                'recent_jobs',
                'pending_jobs',
                'reserved_jobs',
                'delayed_jobs',
                config('horizon.prefix'),
                $queue,
                $cursor
            );

            $count += $result[0];
            $cursor = $result[1];
        } while ($cursor !== '0');

        return $count;
    }

    /**
     * Get the Redis connection instance.
     *
     * @return \Illuminate\Redis\Connections\Connection
     */
    protected function connection()
    {
        return $this->redis->connection('horizon');
    }
}
