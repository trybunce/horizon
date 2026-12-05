<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Queue\Factory as QueueFactory;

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
     * Create a new job mover instance.
     *
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @return void
     */
    public function __construct(QueueFactory $queues)
    {
        $this->queues = $queues;
    }

    /**
     * Move the jobs waiting on the given queue onto another queue, ready jobs before delayed jobs.
     *
     * @param  string  $connection
     * @param  string  $from
     * @param  string  $toConnection
     * @param  string  $to
     * @param  array{source?: string, limit?: int|null}  $options
     * @return array{moved: int, skipped: int, dry_run: bool}
     */
    public function move($connection, $from, $toConnection, $to, array $options = [])
    {
        $source = $this->queues->connection($connection);
        $target = $this->queues->connection($toConnection);

        $limit = (int) ($options['limit'] ?? static::DEFAULT_LIMIT);

        $moved = 0;

        foreach ($this->types($options['source'] ?? 'ready') as $type) {
            $moved += $this->moveInChunks($source, $from, $target, $to, $type, $limit - $moved);
        }

        return ['moved' => $moved, 'skipped' => 0, 'dry_run' => false];
    }

    /**
     * Move up to the given number of jobs of the given type, a chunk at a time.
     *
     * @param  \Laravel\Horizon\RedisQueue  $source
     * @param  string  $from
     * @param  \Laravel\Horizon\RedisQueue  $target
     * @param  string  $to
     * @param  string  $type  "ready" or "delayed"
     * @param  int  $limit
     * @return int
     */
    protected function moveInChunks(RedisQueue $source, $from, RedisQueue $target, $to, $type, $limit)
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
        }

        return $moved;
    }

    /**
     * Get the types of waiting jobs the given source covers.
     *
     * @param  string  $source  "ready", "delayed" or "both"
     * @return array<int, string>
     */
    protected function types($source)
    {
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
