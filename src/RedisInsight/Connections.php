<?php

namespace Laravel\Horizon\RedisInsight;

use Illuminate\Support\ConfigurationUrlParser;
use Laravel\Horizon\Alerts\Fleet;

class Connections
{
    /**
     * Get the distinct Redis servers Horizon uses.
     *
     * These are the "horizon" connection and the Redis connections of the queue connections the
     * configured supervisors work. Connections to the same host, port and database are one
     * server, named "horizon" when Horizon keeps its data there, otherwise after the first
     * Redis connection. The hosts are only compared, never returned.
     *
     * @return array<int, array{name: string, redis: string, horizon: bool, cluster: bool, redis_connections: array<int, string>, queue_connections: array<int, string>}>
     */
    public function all()
    {
        $servers = [];

        $this->add($servers, 'horizon', (string) config('horizon.use', 'default'), null);

        foreach ($this->queueConnections() as $queueConnection) {
            $config = config("queue.connections.{$queueConnection}");

            if (($config['driver'] ?? null) === 'redis') {
                $redis = (string) ($config['connection'] ?? 'default');

                $this->add($servers, $redis, $redis, $queueConnection);
            }
        }

        return array_values($servers);
    }

    /**
     * Add the given Redis connection to the servers, or note it on the server it shares.
     *
     * @param  array  $servers
     * @param  string  $redis
     * @param  string  $configured
     * @param  string|null  $queueConnection
     * @return void
     */
    protected function add(array &$servers, $redis, $configured, $queueConnection)
    {
        $identity = $this->identity($redis);

        $servers[$identity] ??= [
            'name' => $redis,
            'redis' => $redis,
            'horizon' => $redis === 'horizon',
            'cluster' => $this->isCluster($redis),
            'redis_connections' => [],
            'queue_connections' => [],
        ];

        if (! in_array($configured, $servers[$identity]['redis_connections'], true)) {
            $servers[$identity]['redis_connections'][] = $configured;
        }

        if (! is_null($queueConnection) && ! in_array($queueConnection, $servers[$identity]['queue_connections'], true)) {
            $servers[$identity]['queue_connections'][] = $queueConnection;
        }
    }

    /**
     * Get the names of the queue connections the configured supervisors work.
     *
     * @return array<int, string>
     */
    protected function queueConnections()
    {
        return collect(app(Fleet::class)->configuredSupervisors())
            ->map(fn ($options) => (string) $options->connection)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Get what identifies the server of the given Redis connection: its host, port and database.
     *
     * A cluster is identified by its nodes. Like the Redis manager, a standalone connection of a
     * name wins over a cluster of the same name.
     *
     * @param  string  $redis
     * @return string
     */
    protected function identity($redis)
    {
        $config = $this->config($redis);

        if (is_null($config)) {
            return 'unknown:'.$redis;
        }

        if ($this->isCluster($redis)) {
            $nodes = collect($config)
                ->filter(fn ($node, $key) => is_int($key) && is_array($node))
                ->map(fn ($node) => $this->server($node, false))
                ->sort()
                ->implode(',');

            return 'cluster:'.$nodes;
        }

        return $this->server($config, true);
    }

    /**
     * Get the host, port and optionally the database of the given connection configuration.
     *
     * @param  array  $config
     * @param  bool  $database
     * @return string
     */
    protected function server(array $config, $database)
    {
        if (isset($config['url'])) {
            $config = (new ConfigurationUrlParser)->parseConfiguration($config);
        }

        $server = strtolower((string) ($config['host'] ?? '127.0.0.1')).':'.(int) ($config['port'] ?? 6379);

        return $database ? $server.'/'.(int) ($config['database'] ?? 0) : $server;
    }

    /**
     * Get the configuration of the given Redis connection.
     *
     * @param  string  $redis
     * @return array|null
     */
    protected function config($redis)
    {
        if (! in_array($redis, ['client', 'options', 'clusters'], true) && is_array($config = config("database.redis.{$redis}"))) {
            return $config;
        }

        return is_array($config = config("database.redis.clusters.{$redis}")) ? $config : null;
    }

    /**
     * Determine if the given Redis connection is a cluster.
     *
     * @param  string  $redis
     * @return bool
     */
    protected function isCluster($redis)
    {
        return (in_array($redis, ['client', 'options', 'clusters'], true) || ! is_array(config("database.redis.{$redis}")))
            && is_array(config("database.redis.clusters.{$redis}"));
    }
}
