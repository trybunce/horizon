<?php

namespace Laravel\Horizon\RedisInsight;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Laravel\Horizon\Alerts\Fleet;
use Throwable;

class QueueSizes
{
    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queue;

    /**
     * Create a new instance.
     *
     * @param  \Illuminate\Contracts\Queue\Factory  $queue
     * @return void
     */
    public function __construct(QueueFactory $queue)
    {
        $this->queue = $queue;
    }

    /**
     * Get the bytes the ready, delayed and reserved jobs of each configured queue take, largest first.
     *
     * A queue whose sizes can not be read is marked unavailable with the reason.
     *
     * @return array<int, array{connection: string, queue: string, available: bool, unavailable: string|null, ready_bytes: int|null, delayed_bytes: int|null, reserved_bytes: int|null, bytes: int|null}>
     */
    public function sample()
    {
        $queues = array_map(function ($served) {
            [$connection, $queue] = explode(':', $served, 2);

            return $this->measure($connection, $queue);
        }, app(Fleet::class)->servedQueues());

        usort($queues, fn ($a, $b) => [$b['bytes'] ?? -1, $a['connection'], $a['queue']] <=> [$a['bytes'] ?? -1, $b['connection'], $b['queue']]);

        return $queues;
    }

    /**
     * Get the bytes the jobs of the given queue take.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return array
     */
    protected function measure($connection, $queue)
    {
        try {
            $queues = $this->queue->connection($connection);

            $key = method_exists($queues, 'redisKey') ? $queues->redisKey($queue) : 'queues:'.$queue;

            $client = new RedisClient($queues->getConnection());

            $prefix = $client->prefix();

            $sizes = $client->memoryUsage([$prefix.$key, $prefix.$key.':delayed', $prefix.$key.':reserved']);
        } catch (Throwable $e) {
            return [
                'connection' => $connection, 'queue' => $queue, 'available' => false, 'unavailable' => Failure::describe('MEMORY USAGE', $e),
                'ready_bytes' => null, 'delayed_bytes' => null, 'reserved_bytes' => null, 'bytes' => null,
            ];
        }

        [$ready, $delayed, $reserved] = array_map(fn ($bytes) => (int) $bytes, array_values($sizes));

        return [
            'connection' => $connection, 'queue' => $queue, 'available' => true, 'unavailable' => null,
            'ready_bytes' => $ready, 'delayed_bytes' => $delayed, 'reserved_bytes' => $reserved, 'bytes' => $ready + $delayed + $reserved,
        ];
    }
}
