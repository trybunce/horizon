# Redis Insight and Payload Sizes

## Where to Find It

Both are specific to this Horizon build, are on by default and are shown on the Redis screen (`/horizon/redis`). They are configured in the `payloads` and `redis_insight` options of `config/horizon.php`, and read by `GET /horizon/api/redis`, `GET /horizon/api/payloads` and the MCP tool `get-redis-insight`.

## What to Watch For

### Payload sizes are recorded at push, in the same Redis call

```php
'payloads' => [
    'enabled' => env('HORIZON_PAYLOAD_SIZES', true),
    'sample_rate' => 1.0,
    'warn_bytes' => 262144,
],
```

- Every push (`push`, `later`, front-of-queue and raw pushes) records the payload's size per job class and per queue: count, total, largest, large count and a histogram (≤ 1 KB, ≤ 10 KB, ≤ 100 KB, ≤ 1 MB, > 1 MB) in the `trends` buckets, plus the largest size ever recorded.
- The size is added to the pipeline that stores the pushed job, so it costs no extra round trip.
- A `sample_rate` below 1 records only that share of pushes, so counts and the `large_payloads` alert only see the sampled ones.
- A payload over `warn_bytes` is listed as a recent large payload and logged as `job.payload_large` (warning) on the `log_channel`, sampled or not. `0` turns the warning off.

### One master samples Redis per interval

```php
'redis_insight' => [
    'enabled' => env('HORIZON_REDIS_INSIGHT', true),
    'interval' => 300,
    'keyspace_sample' => true,
    'max_keys' => 2000,
    'time_budget_ms' => 500,
],
```

- Every `interval` seconds, one master supervisor reads INFO of each distinct Redis server Horizon uses: the `horizon` connection and the Redis connections of the configured supervisors' queue connections, de-duplicated by host, port and database. Each node of a cluster is read and combined.
- Only `used_memory`, `used_memory_peak`, `maxmemory`, `maxmemory_policy`, `mem_fragmentation_ratio`, `evicted_keys`, `expired_keys`, `connected_clients` and `redis_version` are kept. Hosts and paths never are.
- The keyspace sample scans Horizon's prefix and runs `MEMORY USAGE` per key, grouped into families (job records, job lists, tags, metrics, trends, insights, locks, schedule, alerts, other), until `max_keys` or `time_budget_ms`. It also measures each configured queue's pending, delayed and reserved lists.
- Managed Redis that refuses INFO, SCAN or MEMORY USAGE shows the server, sample or sizes as unavailable with the error code; nothing is thrown.

### Read the eviction policy first

- `allkeys-*` may evict the lists that hold queued jobs, which are lost without failing (critical).
- `volatile-*` may evict keys with a TTL, such as Horizon's job records (warning).
- `noeviction` refuses writes when Redis is full, so pushes fail loudly instead (ok). Recommend it for queue servers.

### Alerts and Prometheus

The `redis_memory_high`, `redis_eviction_policy` and `large_payloads` alert checks and the Prometheus series `redis_used_memory_bytes`, `redis_maxmemory_bytes`, `redis_evicted_keys_total` (by `connection`) and `job_payload_bytes_max` (by `job_class`) read these samples.
