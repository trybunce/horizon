<?php

namespace Laravel\Horizon\RedisInsight;

use Illuminate\Redis\Connections\PredisClusterConnection;
use RuntimeException;
use Traversable;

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
     * Each master node of a cluster is asked on its own, through the client's list of nodes.
     *
     * @return array<int, mixed>
     *
     * @throws \RuntimeException
     */
    public function info()
    {
        $client = $this->connection->client();

        if ($client instanceof \RedisCluster) {
            return array_map(fn ($node) => $client->info($node), $client->_masters());
        }

        if ($this->connection instanceof PredisClusterConnection) {
            if (! $client instanceof Traversable) {
                throw new RuntimeException('The nodes of the cluster can not be listed.');
            }

            return array_values(array_map(fn ($node) => $node->info(), iterator_to_array($client)));
        }

        return [$this->connection->info()];
    }
}
