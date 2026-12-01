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
     * The captured job arguments.
     *
     * @var array|null
     */
    public $arguments;

    /**
     * Create a new event instance.
     *
     * @param  string  $payload
     * @param  int|null  $delay
     * @param  array|null  $arguments
     * @return void
     */
    public function __construct($payload, $delay = null, $arguments = null)
    {
        parent::__construct($payload);

        $this->delay = $delay;
        $this->arguments = $arguments;
    }
}
