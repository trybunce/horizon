<?php

namespace Laravel\Horizon\RedisInsight;

class RedisClient
{
    /**
     * The Redis connection instance.
     *
     * @var \Illuminate\Redis\Connections\Connection
     */
    public $connection;

    /**
     * Create a new client instance.
     *
     * @param  \Illuminate\Redis\Connections\Connection  $connection
     * @return void
     */
    public function __construct($connection)
    {
        $this->connection = $connection;
    }

    /**
     * Get the INFO response of each node of the connection, in the shape the client returns it.
     *
     * @return array<int, mixed>
     */
    public function info()
    {
        return [$this->connection->info()];
    }
}
