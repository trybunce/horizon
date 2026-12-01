<?php

namespace Laravel\Horizon\Events;

class JobPending extends RedisEvent
{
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
     * @param  array|null  $arguments
     * @return void
     */
    public function __construct($payload, $arguments = null)
    {
        parent::__construct($payload);

        $this->arguments = $arguments;
    }
}
