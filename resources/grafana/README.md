# Horizon Grafana Dashboard

`horizon-dashboard.json` is a Grafana dashboard for the metrics Horizon exports to Prometheus. It has an overview and rows for queues, job classes and supervisors, filtered by the `queue` and `job_class` variables.

## Enable the Prometheus endpoint

The endpoint is off by default. Enable it in your `.env` file:

```ini
HORIZON_PROMETHEUS_ENABLED=true

# Optional, these are the defaults:
HORIZON_PROMETHEUS_PATH=           # "{horizon path}/prometheus", so /horizon/prometheus
HORIZON_PROMETHEUS_ALLOWED_IPS=127.0.0.1,::1
HORIZON_PROMETHEUS_PREFIX=horizon
```

The endpoint has no session and does not use Horizon's dashboard authorization, so only the allowed IPs may scrape it. Add the address of your Prometheus server: exact IPv4 or IPv6 addresses, CIDR ranges such as `10.0.0.0/8`, or `*` for any address. Behind a load balancer or proxy, Laravel sees the proxy's address unless you configure trusted proxies. You may add your own middleware, such as basic authentication, with the `horizon.prometheus.middleware` option. They run after the IP check.

Every application server reads the same Horizon data from Redis, so scrape one target only. Otherwise every series is counted once per server.

## Scrape Horizon with Prometheus

```yaml
scrape_configs:
  - job_name: horizon
    scrape_interval: 15s
    scheme: https
    metrics_path: /horizon/prometheus
    static_configs:
      - targets: ['app.example.com']
```

## Import the dashboard

1. Publish the dashboard with `php artisan vendor:publish --tag=horizon-grafana`. It is copied to the `grafana` directory of your application.
2. In Grafana, open **Dashboards**, then **New** and **Import**.
3. Upload `grafana/horizon-dashboard.json`, select the Prometheus data source that scrapes Horizon and click **Import**.

The dashboard queries metrics with the default `horizon` prefix. If you change `HORIZON_PROMETHEUS_PREFIX`, replace `horizon_` in the dashboard's queries before you import it.

The memory, CPU and worker restart panels stay empty unless Horizon insights are enabled (`HORIZON_INSIGHTS=true`).
