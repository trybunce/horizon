<?php

namespace Laravel\Horizon;

use Illuminate\Queue\Worker as BaseWorker;

class Worker extends BaseWorker
{
    /**
     * The weight of each queue the worker serves.
     *
     * @var array<string, int>
     */
    protected $queueWeights = [];

    /**
     * The weighted draw that orders the queues on each poll.
     *
     * @var \Laravel\Horizon\WeightedQueueOrder|null
     */
    protected $queueOrder;

    /**
     * Create a new Horizon worker that shares the dependencies of the given worker.
     *
     * @param  \Illuminate\Queue\Worker  $worker
     * @return static
     */
    public static function fromWorker(BaseWorker $worker)
    {
        return new static(
            $worker->manager,
            $worker->events,
            $worker->exceptions,
            $worker->isDownForMaintenance,
            $worker->resetScope
        );
    }

    /**
     * Set the queue weights used to order the queues on each poll.
     *
     * @param  array<string, int>  $weights
     * @param  \Laravel\Horizon\WeightedQueueOrder|null  $order
     * @return $this
     */
    public function setQueueWeights(array $weights, ?WeightedQueueOrder $order = null)
    {
        $this->queueWeights = $weights;
        $this->queueOrder = $order ?? new WeightedQueueOrder;

        return $this;
    }

    /**
     * Get the next job from the queue connection.
     *
     * @param  \Illuminate\Contracts\Queue\Queue  $connection
     * @param  string  $queue
     * @return \Illuminate\Contracts\Queue\Job|null
     */
    #[\Override]
    protected function getNextJob($connection, $queue)
    {
        return parent::getNextJob($connection, $this->orderQueues($queue));
    }

    /**
     * Order the given comma separated queues for the next poll.
     *
     * @param  string  $queue
     * @return string
     */
    protected function orderQueues($queue)
    {
        if (empty($this->queueWeights)) {
            return $queue;
        }

        return implode(',', $this->queueOrder->draw(explode(',', $queue), $this->queueWeights));
    }
}
