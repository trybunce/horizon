# Laravel Horizon

- Horizon runs and monitors this application's Redis queues. Its supervisors, alerts, metrics and dashboard features are configured in `config/horizon.php`, whose comments describe every option of this Horizon build.
- IMPORTANT: Activate `configuring-horizon` every time you're working with Horizon's configuration, supervisors, dashboard, metrics or job middleware, and `horizon-alerts` for alert checks and their delivery.
- When the `horizon` MCP server is available (it needs the `laravel/mcp` package), use its read-only tools to inspect queues, workers, jobs and metrics before changing Horizon's configuration.
