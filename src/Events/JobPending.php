<?php

namespace Laravel\Horizon\Events;

class JobPending extends RedisEvent
{
    /**
     * The delay in seconds before the job becomes available, if it was pushed with a delay.
     *
     * @var int|null
     */
    public $delay;

    /**
     * Create a new event instance.
     *
     * @param  string  $payload
     * @param  int|null  $delay
     * @return void
     */
    public function __construct($payload, $delay = null)
    {
        parent::__construct($payload);

        $this->delay = $delay;
    }
}
