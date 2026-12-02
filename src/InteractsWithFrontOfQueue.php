<?php

namespace Laravel\Horizon;

trait InteractsWithFrontOfQueue
{
    /**
     * Indicates if the job should be pushed onto the front of the queue.
     *
     * @var bool
     */
    public $pushToFront = false;

    /**
     * Push the job onto the front of the queue instead of the back.
     *
     * Delayed jobs ignore this and join the back of the queue once they are due.
     *
     * @return $this
     */
    public function onFront()
    {
        $this->pushToFront = true;

        return $this;
    }
}
