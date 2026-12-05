# Prometheus & Grafana

## Where to Find It

The Prometheus endpoint is specific to this Horizon build and is configured in the `prometheus` option of `config/horizon.php`. The published `grafana/README.md` walks through scraping and importing the dashboard.

## What to Watch For

### The endpoint is off by default and guarded by an IP allowlist, not the dashboard gate

```ini
HORIZON_PROMETHEUS_ENABLED=true
HORIZON_PROMETHEUS_ALLOWED_IPS=10.0.0.0/8
```

The endpoint is served at `/horizon/prometheus` (`HORIZON_PROMETHEUS_PATH`) without a session and without the viewHorizon gate. Only the allowed IPs may scrape it: exact IPv4 or IPv6 addresses, CIDR ranges, or `*`; others get a 403. Behind a load balancer the IP is the proxy's unless trusted proxies are configured. Middleware in `prometheus.middleware`, such as basic authentication, run after the IP check.

### Scrape one target only

Every application server reads the same Horizon data from Redis, so scraping several servers counts every series once per server.

### What is exported

Metric names start with `HORIZON_PROMETHEUS_PREFIX` (`horizon`) and an underscore:

- per job class (`job_class` label) and queue (`queue` label): `processed_total`, `failed_total`, `retried_total`, `timed_out_total`, `runtime_seconds`, `wait_seconds`, and with insights `memory_peak_bytes`, `memory_growth_bytes`, `cpu_seconds`
- queue state: `queue_length`, `queue_oldest_pending_seconds`, `queue_processes`, `queue_paused`, `queue_time_to_clear_seconds`
- supervisors and masters: `supervisor_processes`, `supervisor_memory_bytes`, `supervisor_memory_limit_bytes`, `master_supervisor_memory_bytes`, `master_supervisor_paused`, and with insights `worker_restarts_total` by `reason`
- `jobs` by `status`, `recent_jobs`, `recent_failed_jobs`, `up` and `scrape_duration_seconds`
- with Redis insight, per Redis server (`connection` label): `redis_used_memory_bytes`, `redis_maxmemory_bytes` and `redis_evicted_keys_total`; with payload sizes, `job_payload_bytes_max` per `job_class` over the trends window

The `*_total` counters come from the running totals, so they only reset when `horizon:clear-metrics` runs.

### Publish the Grafana dashboard

```bash
php artisan vendor:publish --tag=horizon-grafana
```

Import `grafana/horizon-dashboard.json` and pick the Prometheus data source. With a custom prefix, replace `horizon_` in its queries before importing. The memory, CPU and restart panels need insights.
