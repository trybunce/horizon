<?php

namespace Laravel\Horizon;

trait ServiceBindings
{
    /**
     * All of the service bindings for Horizon.
     *
     * @var array
     */
    public $serviceBindings = [
        // General services...
        Alerts\AlertManager::class,
        Alerts\AlertNotifier::class,
        Alerts\AlertRepository::class,
        AutoScaler::class,
        Contracts\ExportsMeasurements::class => PrometheusExporter::class,
        Contracts\HorizonCommandQueue::class => RedisHorizonCommandQueue::class,
        JobResourceMeter::class,
        Listeners\ReleaseLostJobs::class,
        Listeners\RunAlertChecks::class,
        Listeners\SampleInsights::class,
        Listeners\SampleRedisInsight::class,
        Locks\DebouncedJobs::class,
        Listeners\TrimRecentJobs::class,
        Listeners\TrimFailedJobs::class,
        Listeners\TrimMonitoredJobs::class,
        Listeners\VerifyLockIndex::class,
        Listeners\RecordScheduledTasks::class,
        Lock::class,
        ReleaseReasons::class,
        Stopwatch::class,

        // Repository services...
        Contracts\FailureGroupRepository::class => Repositories\RedisFailureGroupRepository::class,
        Contracts\InsightsRepository::class => Repositories\RedisInsightsRepository::class,
        Contracts\JobRepository::class => Repositories\RedisJobRepository::class,
        Contracts\MasterSupervisorRepository::class => Repositories\RedisMasterSupervisorRepository::class,
        Contracts\MetricsRepository::class => Repositories\RedisMetricsRepository::class,
        Contracts\PayloadSizeRepository::class => Repositories\RedisPayloadSizeRepository::class,
        Contracts\ProcessRepository::class => Repositories\RedisProcessRepository::class,
        Contracts\RedisInsightRepository::class => Repositories\RedisRedisInsightRepository::class,
        Contracts\ScheduleRepository::class => Repositories\RedisScheduleRepository::class,
        Contracts\SupervisorRepository::class => Repositories\RedisSupervisorRepository::class,
        Contracts\TagRepository::class => Repositories\RedisTagRepository::class,
        Contracts\TrendRepository::class => Repositories\RedisTrendRepository::class,
        Contracts\WorkloadRepository::class => Repositories\RedisWorkloadRepository::class,

        // Notifications...
        Contracts\AlertNotification::class => Notifications\AlertNotification::class,
        Contracts\LongWaitDetectedNotification::class => Notifications\LongWaitDetected::class,
    ];
}
