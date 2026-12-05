<?php

namespace Laravel\Horizon\Events;

use Laravel\Horizon\JobPayload;

class JobsMoved
{
    /**
     * The name of the connection the jobs were moved from.
     *
     * @var string
     */
    public $connection;

    /**
     * The queue the jobs were moved from.
     *
     * @var string
     */
    public $from;

    /**
     * The name of the connection the jobs were moved to.
     *
     * @var string
     */
    public $toConnection;

    /**
     * The queue the jobs were moved to.
     *
     * @var string
     */
    public $to;

    /**
     * The payloads of the moved jobs.
     *
     * @var \Illuminate\Support\Collection<int, \Laravel\Horizon\JobPayload>
     */
    public $payloads;

    /**
     * Indicates if the moved jobs are delayed rather than ready to process.
     *
     * @var bool
     */
    public $delayed;

    /**
     * Create a new event instance.
     *
     * @param  string  $connection
     * @param  string  $from
     * @param  string  $toConnection
     * @param  string  $to
     * @param  array<int, string>  $payloads
     * @param  bool  $delayed
     * @return void
     */
    public function __construct($connection, $from, $toConnection, $to, $payloads, $delayed = false)
    {
        $this->connection = $connection;
        $this->from = $from;
        $this->toConnection = $toConnection;
        $this->to = $to;
        $this->delayed = $delayed;

        $this->payloads = collect($payloads)->map(fn ($payload) => new JobPayload($payload));
    }
}
