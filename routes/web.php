<?php

use Illuminate\Support\Facades\Route;

Route::prefix('api')->group(function () {
    // Dashboard Routes...
    Route::get('/stats', 'DashboardStatsController@index')->name('horizon.stats.index');

    // Pause Routes...
    Route::post('/pause', 'PauseController@store')->name('horizon.pause.store');
    Route::delete('/pause', 'PauseController@destroy')->name('horizon.pause.destroy');

    // Queue Pause Routes...
    Route::delete('/queues/pause', 'QueuePauseController@resumeAll')->name('horizon.queues-pause.destroy-all');
    Route::post('/queues/{connection}/{queue}/pause', 'QueuePauseController@store')->name('horizon.queues-pause.store');
    Route::delete('/queues/{connection}/{queue}/pause', 'QueuePauseController@destroy')->name('horizon.queues-pause.destroy');

    // Workload Routes...
    Route::get('/workload', 'WorkloadController@index')->name('horizon.workload.index');

    // Master Supervisor Routes...
    Route::get('/masters', 'MasterSupervisorController@index')->name('horizon.masters.index');

    // Monitoring Routes...
    Route::get('/monitoring', 'MonitoringController@index')->name('horizon.monitoring.index');
    Route::post('/monitoring', 'MonitoringController@store')->name('horizon.monitoring.store');
    Route::get('/monitoring/{tag}', 'MonitoringController@paginate')->name('horizon.monitoring-tag.paginate');
    Route::delete('/monitoring/{tag}', 'MonitoringController@destroy')
        ->name('horizon.monitoring-tag.destroy')
        ->where('tag', '.*');

    // Metric Overview Routes...
    Route::get('/metrics/overview/{type}', 'MetricsOverviewController@show')
        ->name('horizon.metrics-overview.show')
        ->where('type', 'jobs|queues');

    // Job Metric Routes...
    Route::get('/metrics/jobs', 'JobMetricsController@index')->name('horizon.jobs-metrics.index');
    Route::get('/metrics/jobs/{id}', 'JobMetricsController@show')->name('horizon.jobs-metrics.show');

    // Queue Metric Routes...
    Route::get('/metrics/queues', 'QueueMetricsController@index')->name('horizon.queues-metrics.index');
    Route::get('/metrics/queues/{id}', 'QueueMetricsController@show')->name('horizon.queues-metrics.show');

    // Task Metric Routes...
    Route::get('/metrics/tasks', 'TaskMetricsController@index')->name('horizon.tasks-metrics.index');
    Route::get('/metrics/task', 'TaskMetricsController@snapshots')->name('horizon.tasks-metrics.show');

    // Trend Routes...
    Route::get('/trends', 'TrendsController@index')->name('horizon.trends.index');

    // Insight Routes...
    Route::get('/restarts', 'InsightsController@restarts')->name('horizon.restarts.index');
    Route::get('/restarts/supervisors', 'InsightsController@restartsBySupervisor')->name('horizon.restarts-supervisors.index');
    Route::get('/worker-resources', 'InsightsController@workerResources')->name('horizon.worker-resources.index');
    Route::get('/supervisor-insights', 'InsightsController@supervisors')->name('horizon.supervisor-insights.index');

    // Redis Insight Routes...
    Route::get('/redis', 'RedisInsightController@index')->name('horizon.redis.index');
    Route::get('/payloads', 'PayloadSizesController@index')->name('horizon.payloads.index');

    // Alert Routes...
    Route::get('/alerts', 'AlertsController@index')->name('horizon.alerts.index');
    Route::get('/alerts/history', 'AlertsController@history')->name('horizon.alerts.history');
    Route::get('/alerts/checks', 'AlertsController@checks')->name('horizon.alerts.checks');
    Route::post('/alerts/acknowledge', 'AlertsController@acknowledge')->name('horizon.alerts.acknowledge');
    Route::post('/alerts/snooze', 'AlertsController@snooze')->name('horizon.alerts.snooze');
    Route::post('/alerts/clear', 'AlertsController@clear')->name('horizon.alerts.clear');
    Route::post('/alerts/test', 'AlertsController@test')->name('horizon.alerts.test');
    Route::post('/alerts/quiet', 'AlertsController@suppress')->name('horizon.alerts.quiet.store');
    Route::delete('/alerts/quiet', 'AlertsController@endQuietWindow')->name('horizon.alerts.quiet.destroy');

    // Schedule Routes...
    Route::get('/schedule', 'ScheduleController@index')->name('horizon.schedule.index');
    Route::post('/schedule/{id}/run', 'ScheduleController@run')->name('horizon.schedule.run');
    Route::post('/schedule/{id}/pause', 'ScheduleController@pause')->name('horizon.schedule.pause');
    Route::delete('/schedule/{id}/pause', 'ScheduleController@resume')->name('horizon.schedule.resume');

    // Batches Routes...
    Route::get('/batches', 'BatchesController@index')->name('horizon.jobs-batches.index');
    Route::get('/batches/{id}', 'BatchesController@show')->name('horizon.jobs-batches.show');
    Route::post('/batches/retry/{id}', 'BatchesController@retry')->name('horizon.jobs-batches.retry');

    // Job Routes...
    Route::get('/jobs/pending', 'PendingJobsController@index')->name('horizon.pending-jobs.index');
    Route::get('/jobs/reserved', 'ReservedJobsController@index')->name('horizon.reserved-jobs.index');
    Route::delete('/jobs/reserved/stale', 'ReservedJobsController@destroyStale')->name('horizon.reserved-jobs.destroy-stale');
    Route::get('/jobs/delayed', 'DelayedJobsController@index')->name('horizon.delayed-jobs.index');
    Route::get('/jobs/queues/{queue}', 'QueueJobsController@index')->name('horizon.queue-jobs.index');
    Route::get('/jobs/completed', 'CompletedJobsController@index')->name('horizon.completed-jobs.index');
    Route::get('/jobs/silenced', 'SilencedJobsController@index')->name('horizon.silenced-jobs.index');
    Route::get('/jobs/failed', 'FailedJobsController@index')->name('horizon.failed-jobs.index');
    Route::get('/jobs/failed/export', 'FailedJobExportController@index')->name('horizon.failed-jobs.export');
    Route::get('/jobs/failed/{id}', 'FailedJobsController@show')->name('horizon.failed-jobs.show');

    // Failure Group Routes...
    Route::get('/failure-groups', 'FailureGroupsController@index')->name('horizon.failure-groups.index');
    Route::get('/failure-groups/{fingerprint}', 'FailureGroupsController@show')->name('horizon.failure-groups.show');
    Route::post('/failure-groups/{fingerprint}/retry', 'FailureGroupsController@retry')->name('horizon.failure-groups.retry');
    Route::delete('/failure-groups/{fingerprint}', 'FailureGroupsController@destroy')->name('horizon.failure-groups.destroy');
    Route::post('/failure-groups/{fingerprint}/resolve', 'FailureGroupsController@resolve')->name('horizon.failure-groups.resolve');
    Route::delete('/failure-groups/{fingerprint}/resolve', 'FailureGroupsController@reopen')->name('horizon.failure-groups.reopen');

    Route::post('/jobs/retry', 'RetryController@storeMany')->name('horizon.retry-jobs.store-many');
    Route::post('/jobs/retry/{id}', 'RetryController@store')->name('horizon.retry-jobs.show');
    Route::post('/jobs/perform', 'PerformJobsController@storeMany')->name('horizon.perform-jobs.store-many');
    Route::post('/jobs/perform/{id}', 'PerformJobsController@store')->name('horizon.perform-jobs.store');
    Route::post('/jobs/stop/{id}', 'StopJobController@store')->name('horizon.stop-jobs.store');
    Route::delete('/jobs', 'QueuedJobsController@destroyMany')->name('horizon.queued-jobs.destroy-many');
    Route::delete('/jobs/{id}', 'QueuedJobsController@destroy')->name('horizon.queued-jobs.destroy');
    Route::get('/jobs/{id}', 'JobsController@show')->name('horizon.jobs.show');

    // Queue Routes...
    Route::delete('/queues/{connection}/{queue}', 'QueuesController@destroy')->name('horizon.queues.destroy');

    // Move Routes...
    Route::get('/queues/move-targets', 'MoveJobsController@targets')->name('horizon.queues-move.targets');
    Route::post('/queues/{connection}/{queue}/move', 'MoveJobsController@store')->name('horizon.queues-move.store');
    Route::post('/jobs/{id}/reschedule', 'RescheduleJobController@store')->name('horizon.jobs-reschedule.store');

    // Lock Routes...
    Route::get('/locks/unique', 'LocksController@index')->name('horizon.locks.index');
    Route::delete('/locks/unique', 'LocksController@destroy')->name('horizon.locks.destroy');
    Route::post('/locks/release', 'LocksController@releaseMany')->name('horizon.locks.release-many');
    Route::post('/locks/release-stranded', 'LocksController@releaseStranded')->name('horizon.locks.release-stranded');
    Route::get('/locks/limits', 'LocksController@limits')->name('horizon.locks.limits');
});

// Catch-all Route...
Route::get('/{view?}', 'HomeController@index')->where('view', '(.*)')->name('horizon.index');
