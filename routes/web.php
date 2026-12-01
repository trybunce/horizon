<?php

use Illuminate\Support\Facades\Route;

Route::prefix('api')->group(function () {
    // Dashboard Routes...
    Route::get('/stats', 'DashboardStatsController@index')->name('horizon.stats.index');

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

    // Job Metric Routes...
    Route::get('/metrics/jobs', 'JobMetricsController@index')->name('horizon.jobs-metrics.index');
    Route::get('/metrics/jobs/{id}', 'JobMetricsController@show')->name('horizon.jobs-metrics.show');

    // Queue Metric Routes...
    Route::get('/metrics/queues', 'QueueMetricsController@index')->name('horizon.queues-metrics.index');
    Route::get('/metrics/queues/{id}', 'QueueMetricsController@show')->name('horizon.queues-metrics.show');

    // Batches Routes...
    Route::get('/batches', 'BatchesController@index')->name('horizon.jobs-batches.index');
    Route::get('/batches/{id}', 'BatchesController@show')->name('horizon.jobs-batches.show');
    Route::post('/batches/retry/{id}', 'BatchesController@retry')->name('horizon.jobs-batches.retry');

    // Job Routes...
    Route::get('/jobs/pending', 'PendingJobsController@index')->name('horizon.pending-jobs.index');
    Route::get('/jobs/reserved', 'ReservedJobsController@index')->name('horizon.reserved-jobs.index');
    Route::get('/jobs/delayed', 'DelayedJobsController@index')->name('horizon.delayed-jobs.index');
    Route::get('/jobs/queues/{queue}', 'QueueJobsController@index')->name('horizon.queue-jobs.index');
    Route::get('/jobs/completed', 'CompletedJobsController@index')->name('horizon.completed-jobs.index');
    Route::get('/jobs/silenced', 'SilencedJobsController@index')->name('horizon.silenced-jobs.index');
    Route::get('/jobs/failed', 'FailedJobsController@index')->name('horizon.failed-jobs.index');
    Route::get('/jobs/failed/{id}', 'FailedJobsController@show')->name('horizon.failed-jobs.show');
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

    // Lock Routes...
    Route::get('/locks/unique', 'LocksController@index')->name('horizon.locks.index');
    Route::delete('/locks/unique', 'LocksController@destroy')->name('horizon.locks.destroy');
    Route::post('/locks/release-stranded', 'LocksController@releaseStranded')->name('horizon.locks.release-stranded');
    Route::get('/locks/limits', 'LocksController@limits')->name('horizon.locks.limits');
});

// Catch-all Route...
Route::get('/{view?}', 'HomeController@index')->where('view', '(.*)')->name('horizon.index');
