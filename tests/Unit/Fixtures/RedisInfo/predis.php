<?php

// The shape Predis returns for INFO on Redis 2.6 and newer: the fields grouped by section.
return [
    'Server' => [
        'redis_version' => '7.2.5',
        'redis_mode' => 'standalone',
        'os' => 'Linux 6.1.0-18-amd64 x86_64',
        'process_id' => '1',
        'run_id' => '6b3f0c0e2d6a4f0e9b1c2d3e4f5a6b7c8d9e0f1a',
        'tcp_port' => '6379',
        'executable' => '/usr/local/bin/redis-server',
        'config_file' => '/etc/redis/redis.conf',
    ],
    'Clients' => [
        'connected_clients' => '12',
        'blocked_clients' => '3',
    ],
    'Memory' => [
        'used_memory' => '104857600',
        'used_memory_human' => '100.00M',
        'used_memory_peak' => '209715200',
        'maxmemory' => '524288000',
        'maxmemory_human' => '500.00M',
        'maxmemory_policy' => 'allkeys-lru',
        'mem_fragmentation_ratio' => '1.37',
    ],
    'Stats' => [
        'expired_keys' => '4521',
        'evicted_keys' => '17',
    ],
    'Replication' => [
        'role' => 'master',
        'master_host' => 'redis-primary.internal',
    ],
    'Keyspace' => [
        'db0' => ['keys' => '559', 'expires' => '460', 'avg_ttl' => '542185766'],
    ],
];
