<?php

namespace Laravel\Horizon\RedisInsight;

use Illuminate\Redis\Connections\PredisClusterConnection;
use Predis\Command\RawCommand;
use Predis\Response\ErrorInterface;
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

    /**
     * Get the prefix the client puts in front of every key.
     *
     * Raw commands are sent without it, so the keys they name must carry it.
     *
     * @return string
     */
    public function prefix()
    {
        $client = $this->connection->client();

        if ($client instanceof \Redis || $client instanceof \RedisCluster) {
            return (string) $client->getOption(\Redis::OPT_PREFIX);
        }

        if ($client instanceof \Predis\ClientInterface) {
            $prefix = $client->getOptions()->prefix ?? null;

            return is_object($prefix) && method_exists($prefix, 'getPrefix') ? (string) $prefix->getPrefix() : '';
        }

        return '';
    }

    /**
     * Get the next keys matching the given pattern from the node holding the given key.
     *
     * @param  string  $node
     * @param  string  $cursor
     * @param  string  $match
     * @param  int  $count
     * @return array{0: string, 1: array<int, string>}
     *
     * @throws \RuntimeException
     */
    public function scan($node, $cursor, $match, $count)
    {
        $result = $this->command($node, ['SCAN', (string) $cursor, 'MATCH', $match, 'COUNT', (string) $count]);

        if (! is_array($result) || count($result) !== 2) {
            throw new RuntimeException('SCAN returned an unexpected reply.');
        }

        return [(string) $result[0], array_map('strval', (array) $result[1])];
    }

    /**
     * Get the bytes each of the given keys takes, pipelined when the client can.
     *
     * The keys must carry the client's prefix. A key that no longer exists takes null.
     *
     * @param  array<int, string>  $keys
     * @param  int  $samples
     * @return array<string, int|null>
     *
     * @throws \RuntimeException
     */
    public function memoryUsage(array $keys, $samples = 5)
    {
        if (empty($keys = array_values(array_unique($keys)))) {
            return [];
        }

        $client = $this->connection->client();

        $command = fn ($key) => ['MEMORY', 'USAGE', $key, 'SAMPLES', (string) $samples];

        if ($client instanceof \Redis) {
            $client->clearLastError();

            $pipe = $client->pipeline();

            foreach ($keys as $key) {
                $pipe->rawCommand(...$command($key));
            }

            $results = $pipe->exec();

            if ($error = $client->getLastError()) {
                throw new RuntimeException($error);
            }
        } elseif ($client instanceof \Predis\ClientInterface && ! $this->connection instanceof PredisClusterConnection) {
            $results = $client->pipeline(function ($pipe) use ($keys, $command) {
                foreach ($keys as $key) {
                    $pipe->executeCommand(RawCommand::create(...$command($key)));
                }
            });

            foreach ($results as $result) {
                if ($result instanceof ErrorInterface) {
                    throw new RuntimeException($result->getMessage());
                }
            }
        } else {
            // The keys of a cluster may live on different nodes, so each is asked on its own...
            $results = array_map(fn ($key) => $this->command($key, $command($key)), $keys);
        }

        return array_combine($keys, array_map(
            fn ($result) => is_numeric($result) ? (int) $result : null, array_values((array) $results)
        ));
    }

    /**
     * Run the given raw command on the node holding the given key, failing on an error reply.
     *
     * @param  string  $node
     * @param  array<int, string>  $command
     * @return mixed
     *
     * @throws \RuntimeException
     */
    protected function command($node, array $command)
    {
        $client = $this->connection->client();

        if ($client instanceof \Redis || $client instanceof \RedisCluster) {
            $client->clearLastError();

            $result = $client instanceof \RedisCluster
                ? $client->rawCommand($node, ...$command)
                : $client->rawCommand(...$command);

            if ($result === false && ($error = $client->getLastError())) {
                throw new RuntimeException($error);
            }

            return $result;
        }

        if ($client instanceof \Predis\ClientInterface) {
            $error = false;

            $result = $this->predisNode($client, $node)->executeRaw($command, $error);

            if ($error) {
                throw new RuntimeException((string) $result);
            }

            return $result;
        }

        return $this->connection->executeRaw($command);
    }

    /**
     * Get a Predis client for the node holding the given key.
     *
     * A Redis Cluster connection finds the node by the key's slot, while client-side sharding
     * finds it by the key itself.
     *
     * @param  \Predis\ClientInterface  $client
     * @param  string  $key
     * @return \Predis\ClientInterface
     */
    protected function predisNode($client, $key)
    {
        if (! $this->connection instanceof PredisClusterConnection) {
            return $client;
        }

        $connection = $client->getConnection();

        if (method_exists($connection, 'getConnectionByKey')) {
            return new \Predis\Client($connection->getConnectionByKey($key), $client->getOptions());
        }

        if (method_exists($connection, 'getConnectionBySlot') && method_exists($connection, 'getClusterStrategy')) {
            return new \Predis\Client(
                $connection->getConnectionBySlot($connection->getClusterStrategy()->getSlotByKey($key)), $client->getOptions()
            );
        }

        return $client;
    }
}
