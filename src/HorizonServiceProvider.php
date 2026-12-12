<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Connectors\RedisConnector;
use Laravel\Horizon\Mcp\HorizonServer;
use Laravel\Mcp\Server\Registrar;
use Laravel\Sentinel\Http\Middleware\SentinelMiddleware;

class HorizonServiceProvider extends ServiceProvider
{
    use EventMap, ServiceBindings;

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Route::middlewareGroup('horizon', [
            SentinelMiddleware::class.':horizon',
            ...config('horizon.middleware', ['web']),
        ]);

        $this->normalizeConfig();
        $this->registerEvents();
        $this->registerRoutes();
        $this->registerMcpServer();
        $this->registerResources();
        $this->offerPublishing();
        $this->registerCommands();
    }

    /**
     * Normalize the Horizon configuration.
     *
     * @return void
     */
    protected function normalizeConfig()
    {
        if (! $this->app['config']->get('horizon.name')) {
            $this->app['config']->set('horizon.name', $this->app['config']->get('app.name'));
        }
    }

    /**
     * Register the Horizon job events.
     *
     * @return void
     */
    protected function registerEvents()
    {
        $events = $this->app->make(Dispatcher::class);

        foreach ($this->events as $event => $listeners) {
            foreach ($listeners as $listener) {
                $events->listen($event, $listener);
            }
        }
    }

    /**
     * Register the Horizon routes.
     *
     * @return void
     */
    protected function registerRoutes()
    {
        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        $this->registerPrometheusRoute();
        $this->registerMcpRoute();

        Route::group([
            'domain' => config('horizon.domain', null),
            'prefix' => config('horizon.path'),
            'namespace' => 'Laravel\Horizon\Http\Controllers',
            'middleware' => 'horizon',
        ], function () {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        });
    }

    /**
     * Register the Prometheus scrape route, if it is enabled.
     *
     * The route is registered before the dashboard's catch-all route and outside its middleware
     * group, so it has no session and skips the dashboard authorization. The IP allowlist
     * guards it instead and runs before the configured middleware.
     *
     * @return void
     */
    protected function registerPrometheusRoute()
    {
        if (! config('horizon.prometheus.enabled', false)) {
            return;
        }

        Route::group([
            'domain' => config('horizon.prometheus.domain') ?: config('horizon.domain'),
            'middleware' => [
                Http\Middleware\AllowPrometheusIps::class,
                ...(array) config('horizon.prometheus.middleware', []),
            ],
        ], function () {
            $path = config('horizon.prometheus.path') ?: trim((string) config('horizon.path'), '/').'/prometheus';

            Route::get('/'.trim($path, '/'), [Http\Controllers\PrometheusController::class, 'index'])
                ->name('horizon.prometheus');
        });
    }

    /**
     * Register the route of the MCP web server, if it is enabled.
     *
     * The route is registered before the dashboard's catch-all route and outside its middleware
     * group, as agents send no session or CSRF token. Sentinel runs first, as it does for the
     * dashboard, then the configured middleware authenticate the agent and the viewHorizon
     * gate decides if it may read Horizon's data. The gate admits everyone in the "local"
     * environment, so the route is only registered there when explicitly allowed.
     *
     * @return void
     */
    protected function registerMcpRoute()
    {
        if (! $this->mcpServerEnabled() || ! config('horizon.mcp.web.enabled', false)) {
            return;
        }

        if ($this->app->environment('local') && ! config('horizon.mcp.web.allow_local', false)) {
            return;
        }

        Route::group([
            'domain' => config('horizon.mcp.web.domain') ?: config('horizon.domain'),
            'middleware' => [
                SentinelMiddleware::class.':horizon',
                ...(array) config('horizon.mcp.web.middleware', []),
                Http\Middleware\Authenticate::class,
            ],
        ], function () {
            $path = config('horizon.mcp.web.path') ?: trim((string) config('horizon.path'), '/').'/mcp';

            $this->app->make(Registrar::class)
                ->web('/'.trim($path, '/'), HorizonServer::class)
                ->name('horizon.mcp');
        });
    }

    /**
     * Register the read-only MCP server, if the laravel/mcp package is installed and it is enabled.
     *
     * @return void
     */
    protected function registerMcpServer()
    {
        if (! $this->mcpServerEnabled()) {
            return;
        }

        $this->app->make(Registrar::class)->local('horizon', HorizonServer::class);
    }

    /**
     * Determine if the MCP server should be registered.
     *
     * @return bool
     */
    protected function mcpServerEnabled()
    {
        return class_exists(Registrar::class) && config('horizon.mcp.enabled', true);
    }

    /**
     * Register the Horizon resources.
     *
     * @return void
     */
    protected function registerResources()
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'horizon');
    }

    /**
     * Setup the resource publishing groups for Horizon.
     *
     * @return void
     */
    protected function offerPublishing()
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../stubs/HorizonServiceProvider.stub' => app_path('Providers/HorizonServiceProvider.php'),
            ], 'horizon-provider');

            $this->publishes([
                __DIR__.'/../config/horizon.php' => config_path('horizon.php'),
            ], 'horizon-config');

            $this->publishes([
                __DIR__.'/../resources/grafana/horizon-dashboard.json' => base_path('grafana/horizon-dashboard.json'),
                __DIR__.'/../resources/grafana/README.md' => base_path('grafana/README.md'),
            ], 'horizon-grafana');
        }
    }

    /**
     * Register the Horizon Artisan commands.
     *
     * @return void
     */
    protected function registerCommands()
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\AlertsCommand::class,
                Console\AlertTestCommand::class,
                Console\CheckCommand::class,
                Console\ClearCommand::class,
                Console\ClearMetricsCommand::class,
                Console\ClearStaleReservedCommand::class,
                Console\ContinueCommand::class,
                Console\ContinueSupervisorCommand::class,
                Console\FailuresCommand::class,
                Console\ForgetFailedCommand::class,
                Console\ForgetFailuresCommand::class,
                Console\HorizonCommand::class,
                Console\InstallCommand::class,
                Console\ListCommand::class,
                Console\ListenCommand::class,
                Console\MoveCommand::class,
                Console\PauseCommand::class,
                Console\PauseSupervisorCommand::class,
                Console\PublishCommand::class,
                Console\PurgeCommand::class,
                Console\ReleaseStrandedLocksCommand::class,
                Console\RescheduleCommand::class,
                Console\RetryFailuresCommand::class,
                Console\RunScheduledTaskCommand::class,
                Console\SupervisorCommand::class,
                Console\SupervisorStatusCommand::class,
                Console\TerminateCommand::class,
                Console\TimeoutCommand::class,
                Console\WorkCommand::class,
            ]);

            if (method_exists($this, 'reloads')) {
                $this->reloads('horizon:terminate', 'queue');
            }
        }

        $this->commands([
            Console\SnapshotCommand::class,
            Console\StatusCommand::class,
            Console\SupervisorsCommand::class,
        ]);
    }

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        if (! defined('HORIZON_PATH')) {
            define('HORIZON_PATH', realpath(__DIR__.'/../'));
        }

        $this->app->bind(Console\WorkCommand::class, function ($app) {
            return new Console\WorkCommand(Worker::fromWorker($app['queue.worker']), $app['cache.store']);
        });

        $this->configure();
        $this->registerServices();
        $this->registerQueueConnectors();

        Horizon::registerDevCommands();
    }

    /**
     * Setup the configuration for Horizon.
     *
     * @return void
     */
    protected function configure()
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/horizon.php', 'horizon'
        );

        Horizon::use(config('horizon.use', 'default'));
    }

    /**
     * Register Horizon's services in the container.
     *
     * @return void
     */
    protected function registerServices()
    {
        foreach ($this->serviceBindings as $key => $value) {
            is_numeric($key)
                ? $this->app->singleton($value)
                : $this->app->singleton($key, $value);
        }
    }

    /**
     * Register the custom queue connectors for Horizon.
     *
     * @return void
     */
    protected function registerQueueConnectors()
    {
        $this->callAfterResolving(QueueManager::class, function ($manager) {
            $manager->addConnector('redis', function () {
                return new RedisConnector($this->app['redis']);
            });
        });
    }
}
