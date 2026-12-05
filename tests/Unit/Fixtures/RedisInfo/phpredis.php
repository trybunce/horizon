<?php

// The shape PhpRedis returns for INFO: every field at the top level, numbers already cast.
return [
    'redis_version' => '6.2.14',
    'redis_mode' => 'standalone',
    'os' => 'Linux 5.10.0-28-cloud-amd64 x86_64',
    'process_id' => 1,
    'run_id' => '1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b',
    'tcp_port' => 6379,
    'executable' => '/data/redis-server',
    'config_file' => '',
    'connected_clients' => 4,
    'used_memory' => 2097152,
    'used_memory_human' => '2.00M',
    'used_memory_peak' => 3145728,
    'maxmemory' => 0,
    'maxmemory_human' => '0B',
    'maxmemory_policy' => 'noeviction',
    'mem_fragmentation_ratio' => 2.5,
    'expired_keys' => 0,
    'evicted_keys' => 0,
    'role' => 'master',
    'db0' => 'keys=10,expires=2,avg_ttl=0',
];
