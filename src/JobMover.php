<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use InvalidArgumentException;
use Laravel\Horizon\Alerts\Fleet;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events\JobsMoved;

class JobMover
{
    /**
     * The number of jobs moved when no limit is given.
     *
     * @var int
     */
    const DEFAULT_LIMIT = 1000;

    /**
     * The most jobs a single move may move.
     *
     * @var int
     */
    const MAX_LIMIT = 10000;

    /**
     * The number of jobs a dry run shows.
     *
     * @var int
     */
    const SAMPLE_SIZE = 5;

    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queues;

    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * The event dispatcher implementation.
     *
     * @var \Illuminate\Contracts\Events\Dispatcher
     */
    public $events;

    /**
     * Create a new job mover instance.
     *
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Illuminate\Contracts\Events\Dispatcher  $events
     * @return void
     */
    public function __construct(QueueFactory $queues, JobRepository $jobs, Dispatcher $events)
    {
        $this->queues = $queues;
        $this->jobs = $jobs;
        $this->events = $events;
    }

    /**
     * Move the jobs waiting on the given queue onto another queue, ready jobs before delayed jobs.
     *
     * Given "ids", only those jobs are moved, in the given order, all of them unless a "limit" is
     * given. Given a "name", only the jobs whose class name or arguments match the search are
     * moved, looking at no more than the configured number of jobs of each source. Jobs that
     * are no longer waiting on the queue by then are skipped. A "dry_run" counts the jobs
     * that would be moved, with a few of them, instead. The "origin" and "user" options
     * tell who moved the jobs.
     *
     * @param  string  $connection
     * @param  string  $from
     * @param  string  $toConnection
     * @param  string  $to
     * @param  array{source?: string, limit?: int|null, ids?: array<int, string>|null, name?: string|null, dry_run?: bool, origin?: string|null, user?: mixed}  $options
     * @return array{moved: int, skipped: int, dry_run: bool, sample?: array<int, array{id: string|null, name: string|null, source: string}>}
     *
     * @throws \InvalidArgumentException
     */
    public function move($connection, $from, $toConnection, $to, array $options = [])
    {
        [$source, $target] = $this->resolve($connection, $from, $toConnection, $to);

        $types = $this->types($options['source'] ?? 'ready');

        $ids = isset($options['ids']) ? array_values(array_unique((array) $options['ids'])) : null;

        // All of the given jobs are moved unless a limit says otherwise...
        $limit = $this->limit($options['limit'] ?? (is_null($ids) ? null : min(max(1, count($ids)), static::MAX_LIMIT)));

        $search = filled($options['name'] ?? null) ? new JobSearch($options['name']) : null;

        if ($options['dry_run'] ?? false) {
            return $this->preview($source, $from, $types, $limit, $search, $ids);
        }

        if (! is_null($ids)) {
            $payloads = $this->waitingPayloads($ids, $source->getConnectionName(), $from);

            $moved = $this->moveExactly(
                $source, $from, $target, $to, $types, array_slice($search ? $this->matching($payloads, $search) : $payloads, 0, $limit), $options
            );

            return ['moved' => $moved, 'skipped' => count($ids) - $moved, 'dry_run' => false];
        }

        if ($search) {
            $matched = $moved = 0;

            foreach ($types as $type) {
                $payloads = $this->scan($source, $from, $type, $search, $limit - $matched);

                $matched += count($payloads);

                $moved += count($this->moveInChunks($source, $from, $target, $to, $type, $payloads, $options));
            }

            return ['moved' => $moved, 'skipped' => $matched - $moved, 'dry_run' => false];
        }

        $moved = 0;

        foreach ($types as $type) {
            $moved += count($this->moveInChunks($source, $from, $target, $to, $type, $limit - $moved, $options));
        }

        return ['moved' => $moved, 'skipped' => 0, 'dry_run' => false];
    }

    /**
     * Count the jobs the given move would move, with the first few of them, without moving any.
     *
     * Given jobs are counted as delayed or ready by their records.
     *
     * @param  \Laravel\Horizon\RedisQueue  $source
     * @param  string  $from
     * @param  array<int, string>  $types
     * @param  int  $limit
     * @param  \Laravel\Horizon\JobSearch|null  $search
     * @param  array<int, string>|null  $ids
     * @return array{moved: int, skipped: int, dry_run: bool, sample: array<int, array{id: string|null, name: string|null, source: string}>}
     */
    protected function preview(RedisQueue $source, $from, array $types, $limit, $search, $ids)
    {
        $count = 0;
        $sample = [];

        foreach ($types as $type) {
            if (($remaining = $limit - $count) < 1) {
                break;
            }

            if (! is_null($ids)) {
                $payloads = $this->waitingPayloads($ids, $source->getConnectionName(), $from, $type);

                $taken = count($payloads = array_slice($search ? $this->matching($payloads, $search) : $payloads, 0, $remaining));
            } elseif ($search) {
                $taken = count($payloads = $this->scan($source, $from, $type, $search, $remaining));
            } else {
                $taken = min($remaining, $type === 'delayed' ? $source->delayedCount($from) : $source->readyNow($from));

                $payloads = $type === 'delayed'
                    ? $source->delayedPayloads($from, 0, static::SAMPLE_SIZE - 1)
                    : $source->readyPayloads($from, 0, static::SAMPLE_SIZE - 1);
            }

            $count += $taken;

            foreach (array_slice($payloads, 0, min($taken, static::SAMPLE_SIZE - count($sample))) as $payload) {
                $job = json_decode($payload, true);

                $sample[] = [
                    'id' => $job['uuid'] ?? $job['id'] ?? null,
                    'name' => $job['displayName'] ?? null,
                    'source' => $type,
                ];
            }
        }

        return [
            'moved' => $count,
            'skipped' => is_null($ids) ? 0 : count($ids) - $count,
            'dry_run' => true,
            'sample' => $sample,
        ];
    }

    /**
     * Determine if a supervisor of this environment's configuration works the given queue.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return bool
     */
    public function served($connection, $queue)
    {
        return in_array($connection.':'.$queue, app(Fleet::class)->servedQueues(), true);
    }

    /**
     * Determine if the given queue is a plain queue name, rather than a list of queues or an internal key.
     *
     * @param  mixed  $queue
     * @return bool
     */
    public static function isPlainQueueName($queue)
    {
        return is_string($queue) && strlen($queue) <= 255 &&
            preg_match('/^[^\s,]+$/', $queue) && ! preg_match('/:(delayed|reserved|notify)$/', $queue);
    }

    /**
     * Get the queue connections of the given move, making sure the move is allowed.
     *
     * @param  string  $connection
     * @param  string  $from
     * @param  string  $toConnection
     * @param  string  $to
     * @return array{0: \Laravel\Horizon\RedisQueue, 1: \Laravel\Horizon\RedisQueue}
     *
     * @throws \InvalidArgumentException
     */
    protected function resolve($connection, $from, $toConnection, $to)
    {
        foreach ([$from, $to] as $queue) {
            if (! static::isPlainQueueName($queue)) {
                throw new InvalidArgumentException("The queue [{$queue}] is not a plain queue name.");
            }
        }

        $source = $this->connection($connection);
        $target = $this->connection($toConnection);

        // Queue connections sharing a Redis connection share their queues...
        if ($from === $to && $source->getConnection() === $target->getConnection()) {
            throw new InvalidArgumentException('The jobs can not be moved onto the queue they wait on.');
        }

        return [$source, $target];
    }

    /**
     * Get the given queue connection, making sure it is a configured Redis queue connection.
     *
     * @param  string  $name
     * @return \Laravel\Horizon\RedisQueue
     *
     * @throws \InvalidArgumentException
     */
    protected function connection($name)
    {
        if (! is_string($name) || (config('queue.connections')[$name]['driver'] ?? null) !== 'redis' ||
            ! ($queue = $this->queues->connection($name)) instanceof RedisQueue) {
            throw new InvalidArgumentException("The [{$name}] connection is not a configured Redis queue connection.");
        }

        return $queue;
    }

    /**
     * Get the validated maximum number of jobs to move.
     *
     * @param  mixed  $limit
     * @return int
     *
     * @throws \InvalidArgumentException
     */
    protected function limit($limit)
    {
        $limit = $limit ?? static::DEFAULT_LIMIT;

        if (filter_var($limit, FILTER_VALIDATE_INT) === false || $limit < 1 || $limit > static::MAX_LIMIT) {
            throw new InvalidArgumentException('The limit must be between 1 and '.static::MAX_LIMIT.'.');
        }

        return (int) $limit;
    }

    /**
     * Move the given payloads, trying each type of waiting job in turn for the payloads not moved yet.
     *
     * @param  \Laravel\Horizon\RedisQueue  $source
     * @param  string  $from
     * @param  \Laravel\Horizon\RedisQueue  $target
     * @param  string  $to
     * @param  array<int, string>  $types
     * @param  array<int, string>  $payloads
     * @param  array  $options
     * @return int
     */
    protected function moveExactly(RedisQueue $source, $from, RedisQueue $target, $to, array $types, array $payloads, array $options)
    {
        $moved = 0;

        foreach ($types as $type) {
            if (empty($payloads)) {
                break;
            }

            $chunk = $this->moveInChunks($source, $from, $target, $to, $type, $payloads, $options);

            $moved += count($chunk);

            $payloads = array_values(array_diff($payloads, $chunk));
        }

        return $moved;
    }

    /**
     * Move up to the given number of jobs, or the given payloads, of the given type a chunk at a time.
     *
     * Each moved chunk is announced, so the records and the log keep up even if the move is cut short.
     *
     * @param  \Laravel\Horizon\RedisQueue  $source
     * @param  string  $from
     * @param  \Laravel\Horizon\RedisQueue  $target
     * @param  string  $to
     * @param  string  $type  "ready" or "delayed"
     * @param  int|array<int, string>  $jobs
     * @param  array  $options
     * @return array<int, string>  The raw payloads of the moved jobs
     */
    protected function moveInChunks(RedisQueue $source, $from, RedisQueue $target, $to, $type, $jobs, array $options)
    {
        $moved = [];

        $chunks = is_array($jobs) ? array_chunk($jobs, $this->chunkSize()) : [];

        while (true) {
            $selection = is_array($jobs) ? array_shift($chunks) : min($this->chunkSize(), $jobs - count($moved));

            if (empty($selection)) {
                break;
            }

            $chunk = $type === 'delayed'
                ? $source->moveDelayed($from, $to, $selection, $target)
                : $source->moveReady($from, $to, $selection, $target);

            // Given payloads that left the queue are skipped, while an empty queue ends the move...
            if (empty($chunk)) {
                if (is_array($jobs)) {
                    continue;
                }

                break;
            }

            array_push($moved, ...$chunk);

            $this->events->dispatch(new JobsMoved(
                $source->getConnectionName(), $from, $target->getConnectionName(), $to, $chunk,
                $type === 'delayed', $options['origin'] ?? null, $options['user'] ?? null
            ));
        }

        return $moved;
    }

    /**
     * Find up to the given number of jobs of the given type that match the search, front of the queue first.
     *
     * The queue is read a chunk at a time and no more than the configured number of jobs are looked at.
     *
     * @param  \Laravel\Horizon\RedisQueue  $source
     * @param  string  $queue
     * @param  string  $type  "ready" or "delayed"
     * @param  \Laravel\Horizon\JobSearch  $search
     * @param  int  $limit
     * @return array<int, string>
     */
    protected function scan(RedisQueue $source, $queue, $type, JobSearch $search, $limit)
    {
        $matches = [];

        $maxScan = max(1, (int) config('horizon.move.max_scan', 50000));

        for ($start = 0; $start < $maxScan && count($matches) < $limit; $start += $this->chunkSize()) {
            $stop = min($start + $this->chunkSize(), $maxScan) - 1;

            $payloads = $type === 'delayed'
                ? $source->delayedPayloads($queue, $start, $stop)
                : $source->readyPayloads($queue, $start, $stop);

            array_push($matches, ...$this->matching($payloads, $search));

            if (count($payloads) < $stop - $start + 1) {
                break;
            }
        }

        return array_slice($matches, 0, $limit);
    }

    /**
     * Get the given raw payloads whose job class name or stored arguments match the search.
     *
     * @param  array<int, string>  $payloads
     * @param  \Laravel\Horizon\JobSearch  $search
     * @return array<int, string>
     */
    protected function matching(array $payloads, JobSearch $search)
    {
        $jobs = [];

        foreach ($payloads as $payload) {
            if (is_array($job = json_decode($payload, true))) {
                $jobs[] = [$payload, (string) ($job['displayName'] ?? ''), (string) ($job['uuid'] ?? $job['id'] ?? '')];
            }
        }

        $arguments = method_exists($this->jobs, 'storedArguments')
            ? $this->jobs->storedArguments(array_values(array_filter(array_column($jobs, 2))))
            : [];

        $matches = [];

        foreach ($jobs as [$payload, $name, $id]) {
            if ($search->matches($name, json_decode($arguments[$id] ?? 'null', true))) {
                $matches[] = $payload;
            }
        }

        return $matches;
    }

    /**
     * Get the raw payloads of the given jobs that Horizon recorded as waiting on the given queue.
     *
     * @param  array<int, string>  $ids
     * @param  string  $connection
     * @param  string  $queue
     * @param  string|null  $type  "ready", "delayed" or null for both
     * @return array<int, string>
     */
    protected function waitingPayloads(array $ids, $connection, $queue, $type = null)
    {
        return $this->jobs->getJobs($ids)
            ->filter(fn ($job) => $job->connection === $connection && $job->queue === $queue &&
                $job->status === 'pending' && is_string($job->payload))
            ->filter(fn ($job) => is_null($type) || ($type === 'delayed') === ((int) $job->delay > 0))
            ->pluck('payload')
            ->values()
            ->all();
    }

    /**
     * Get the types of waiting jobs the given source covers.
     *
     * @param  string  $source  "ready", "delayed" or "both"
     * @return array<int, string>
     *
     * @throws \InvalidArgumentException
     */
    protected function types($source)
    {
        if (! in_array($source, ['ready', 'delayed', 'both'], true)) {
            throw new InvalidArgumentException('The source must be "ready", "delayed" or "both".');
        }

        return $source === 'both' ? ['ready', 'delayed'] : [$source];
    }

    /**
     * Get the number of jobs moved by a single Redis call.
     *
     * @return int
     */
    protected function chunkSize()
    {
        return max(1, (int) config('horizon.move.chunk', 500));
    }
}
