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

    // Trend Routes...
    Route::get('/trends', 'TrendsController@index')->name('horizon.trends.index');

    // Insight Routes...
    Route::get('/restarts', 'InsightsController@restarts')->name('horizon.restarts.index');
    Route::get('/restarts/supervisors', 'InsightsController@restartsBySupervisor')->name('horizon.restarts-supervisors.index');
    Route::get('/worker-resources', 'InsightsController@workerResources')->name('horizon.worker-resources.index');
    Route::get('/supervisor-insights', 'InsightsController@supervisors')->name('horizon.supervisor-insights.index');

    // Batches Routes...
    Route::get('/batches', 'BatchesController@index')->name('horizon.jobs-batches.index');
    Route::get('/batches/{id}', 'BatchesController@show')->name('horizon.jobs-batches.show');
    Route::post('/batches/retry/{id}', 'BatchesController@retry')->name('horizon.jobs-batches.retry');

    // Job Routes...
    Route::get('/jobs/pending', 'PendingJobsController@index')->name('horizon.pending-jobs.index');
    Route::get('/jobs/completed', 'CompletedJobsController@index')->name('horizon.completed-jobs.index');
    Route::get('/jobs/silenced', 'SilencedJobsController@index')->name('horizon.silenced-jobs.index');
    Route::get('/jobs/failed', 'FailedJobsController@index')->name('horizon.failed-jobs.index');
    Route::get('/jobs/failed/{id}', 'FailedJobsController@show')->name('horizon.failed-jobs.show');
    Route::post('/jobs/retry/{id}', 'RetryController@store')->name('horizon.retry-jobs.show');
    Route::get('/jobs/{id}', 'JobsController@show')->name('horizon.jobs.show');
});

// Catch-all Route...
Route::get('/{view?}', 'HomeController@index')->where('view', '(.*)')->name('horizon.index');
