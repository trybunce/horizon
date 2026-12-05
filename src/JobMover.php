<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use InvalidArgumentException;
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
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queues;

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
     * @param  \Illuminate\Contracts\Events\Dispatcher  $events
     * @return void
     */
    public function __construct(QueueFactory $queues, Dispatcher $events)
    {
        $this->queues = $queues;
        $this->events = $events;
    }

    /**
     * Move the jobs waiting on the given queue onto another queue, ready jobs before delayed jobs.
     *
     * The "origin" and "user" options tell who started the move, for the log.
     *
     * @param  string  $connection
     * @param  string  $from
     * @param  string  $toConnection
     * @param  string  $to
     * @param  array{source?: string, limit?: int|null, origin?: string|null, user?: mixed}  $options
     * @return array{moved: int, skipped: int, dry_run: bool}
     *
     * @throws \InvalidArgumentException
     */
    public function move($connection, $from, $toConnection, $to, array $options = [])
    {
        [$source, $target] = $this->resolve($connection, $from, $toConnection, $to);

        $types = $this->types($options['source'] ?? 'ready');

        $limit = $this->limit($options['limit'] ?? null);

        $moved = 0;

        foreach ($types as $type) {
            $moved += $this->moveInChunks($source, $from, $target, $to, $type, $limit - $moved, $options);
        }

        return ['moved' => $moved, 'skipped' => 0, 'dry_run' => false];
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
     * Move up to the given number of jobs of the given type, a chunk at a time, announcing each moved chunk.
     *
     * @param  \Laravel\Horizon\RedisQueue  $source
     * @param  string  $from
     * @param  \Laravel\Horizon\RedisQueue  $target
     * @param  string  $to
     * @param  string  $type  "ready" or "delayed"
     * @param  int  $limit
     * @param  array  $options
     * @return int
     */
    protected function moveInChunks(RedisQueue $source, $from, RedisQueue $target, $to, $type, $limit, array $options)
    {
        $moved = 0;

        while ($moved < $limit) {
            $chunk = $type === 'delayed'
                ? $source->moveDelayed($from, $to, min($this->chunkSize(), $limit - $moved), $target)
                : $source->moveReady($from, $to, min($this->chunkSize(), $limit - $moved), $target);

            if (empty($chunk)) {
                break;
            }

            $moved += count($chunk);

            $this->events->dispatch(new JobsMoved(
                $source->getConnectionName(), $from, $target->getConnectionName(), $to, $chunk,
                $type === 'delayed', $options['origin'] ?? null, $options['user'] ?? null
            ));
        }

        return $moved;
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
