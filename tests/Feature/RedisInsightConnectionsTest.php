<?php

namespace Laravel\Horizon\Tests\Feature;

use Laravel\Horizon\RedisInsight\Connections;
use Laravel\Horizon\Tests\IntegrationTest;

class RedisInsightConnectionsTest extends IntegrationTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'horizon.use' => 'default',
            'horizon.env' => 'production',
            'horizon.defaults' => [],
            'database.redis.default' => ['host' => '127.0.0.1', 'port' => 6379, 'database' => 3],
            'database.redis.horizon' => ['host' => '127.0.0.1', 'port' => 6379, 'database' => 3, 'options' => ['prefix' => 'horizon:']],
        ]);
    }

    public function test_horizon_and_queues_on_the_same_server_are_one_connection()
    {
        $this->supervisors(['redis', 'redis']);

        $this->assertSame([[
            'name' => 'horizon',
            'redis' => 'horizon',
            'horizon' => true,
            'cluster' => false,
            'redis_connections' => ['default'],
            'queue_connections' => ['redis'],
        ]], (new Connections)->all());
    }

    public function test_queues_on_another_database_or_server_are_separate_connections()
    {
        config([
            'queue.connections.jobs' => ['driver' => 'redis', 'connection' => 'jobs', 'queue' => 'default'],
            'queue.connections.mail' => ['driver' => 'redis', 'connection' => 'mail', 'queue' => 'default'],
            'queue.connections.jobs-too' => ['driver' => 'redis', 'connection' => 'jobs-url', 'queue' => 'default'],
            'database.redis.jobs' => ['host' => '127.0.0.1', 'port' => 6379, 'database' => 4],
            'database.redis.jobs-url' => ['url' => 'redis://127.0.0.1:6379/4'],
            'database.redis.mail' => ['host' => 'MAIL.example.com', 'port' => '6380', 'database' => '3'],
        ]);

        $this->supervisors(['redis', 'jobs', 'mail', 'jobs-too']);

        $connections = (new Connections)->all();

        $this->assertSame(['horizon', 'jobs', 'mail'], array_column($connections, 'name'));
        $this->assertSame([['default'], ['jobs', 'jobs-url'], ['mail']], array_column($connections, 'redis_connections'));
        $this->assertSame([['redis'], ['jobs', 'jobs-too'], ['mail']], array_column($connections, 'queue_connections'));
        $this->assertStringNotContainsString('example.com', json_encode($connections));
    }

    public function test_queue_connections_of_other_drivers_are_left_out()
    {
        config(['queue.connections.database' => ['driver' => 'database', 'connection' => 'default']]);

        $this->supervisors(['database']);

        $this->assertSame([[]], array_column((new Connections)->all(), 'queue_connections'));
    }

    public function test_a_cluster_is_identified_by_its_nodes()
    {
        config([
            'queue.connections.clustered' => ['driver' => 'redis', 'connection' => 'clustered', 'queue' => 'default'],
            'queue.connections.clustered-too' => ['driver' => 'redis', 'connection' => 'clustered-too', 'queue' => 'default'],
            'database.redis.clusters.clustered' => [['host' => '10.0.0.1', 'port' => 7000], ['host' => '10.0.0.2', 'port' => 7001]],
            'database.redis.clusters.clustered-too' => [['host' => '10.0.0.2', 'port' => 7001], ['host' => '10.0.0.1', 'port' => 7000]],
        ]);

        $this->supervisors(['clustered', 'clustered-too']);

        $connections = (new Connections)->all();

        $this->assertSame(['horizon', 'clustered'], array_column($connections, 'name'));
        $this->assertSame([false, true], array_column($connections, 'cluster'));
        $this->assertSame(['clustered', 'clustered-too'], $connections[1]['queue_connections']);
    }

    /**
     * Configure one supervisor in production per given queue connection.
     *
     * @param  array<int, string>  $connections
     * @return void
     */
    protected function supervisors(array $connections)
    {
        config(['horizon.environments' => ['production' => collect($connections)->mapWithKeys(fn ($connection, $index) => [
            'supervisor-'.$index => ['connection' => $connection, 'queue' => ['default'], 'maxProcesses' => 1],
        ])->all()]]);
    }
}
