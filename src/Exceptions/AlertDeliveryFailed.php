<?php

namespace Laravel\Horizon\Exceptions;

use RuntimeException;

class AlertDeliveryFailed extends RuntimeException
{
    /**
     * The channel the alert could not be delivered to.
     *
     * @var string
     */
    public $channel;

    /**
     * The class of the exception the channel threw.
     *
     * @var string
     */
    public $exceptionClass;

    /**
     * Create a new exception instance.
     *
     * The original exception is neither kept nor chained, as its message, such as one from an
     * HTTP client, may hold the webhook URL, a token or the body of the response.
     *
     * @param  string  $channel
     * @param  string  $exceptionClass
     * @return void
     */
    public function __construct($channel, $exceptionClass)
    {
        $this->channel = (string) $channel;
        $this->exceptionClass = (string) $exceptionClass;

        parent::__construct("Horizon could not deliver an alert to the [{$this->channel}] channel ({$this->exceptionClass}).");
    }
}
