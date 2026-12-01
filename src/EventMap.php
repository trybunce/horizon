<?php

namespace Laravel\Horizon;

trait EventMap
{
    /**
     * All of the Horizon event / listener mappings.
     *
     * @var array
     */
    protected $events = [
        Events\JobPending::class => [
            Listeners\StoreJob::class,
            Listeners\LogJobLifecycle::class.'@pending',
        ],

        Events\JobPushed::class => [
            Listeners\StoreMonitoredTags::class,
        ],

        Events\JobReserved::class => [
            Listeners\MarkJobAsReserved::class,
            Listeners\StartTimingJob::class,
            Listeners\UpdateJobMetrics::class.'@reserved',
            Listeners\LogJobLifecycle::class.'@reserved',
        ],

        Events\JobReleased::class => [
            Listeners\MarkJobAsReleased::class,
            Listeners\UpdateJobMetrics::class.'@released',
            Listeners\LogJobLifecycle::class.'@released',
        ],

        Events\JobDeleted::class => [
            Listeners\MarkJobAsComplete::class,
            Listeners\UpdateJobMetrics::class,
            Listeners\LogJobLifecycle::class.'@completed',
        ],

        Events\JobsMigrated::class => [
            Listeners\MarkJobsAsMigrated::class,
            Listeners\LogJobLifecycle::class.'@migrated',
        ],

        \Illuminate\Queue\Events\JobExceptionOccurred::class => [
            Listeners\ForgetJobTimer::class,
            Listeners\RecordAttemptException::class,
        ],

        \Illuminate\Queue\Events\JobTimedOut::class => [
            Listeners\RecordAttemptException::class.'@timedOut',
            Listeners\UpdateJobMetrics::class.'@timedOut',
            Listeners\LogJobLifecycle::class.'@timedOut',
        ],

        \Illuminate\Queue\Events\JobInterrupted::class => [
            Listeners\LogJobLifecycle::class.'@interrupted',
        ],

        \Illuminate\Queue\Events\QueueFailedOver::class => [
            Listeners\LogJobLifecycle::class.'@failedOver',
        ],

        \Illuminate\Queue\Events\JobFailed::class => [
            Listeners\ForgetJobTimer::class,
            Listeners\MarshalFailedEvent::class,
        ],

        Events\JobFailed::class => [
            Listeners\MarkJobAsFailed::class,
            Listeners\StoreTagsForFailedJob::class,
            Listeners\UpdateJobMetrics::class.'@failed',
            Listeners\RecordTrends::class.'@failed',
            Listeners\LogJobLifecycle::class.'@failed',
        ],

        \Illuminate\Console\Events\CommandStarting::class => [
            Listeners\RecordScheduledTasks::class.'@tickStarting',
        ],

        \Illuminate\Console\Events\CommandFinished::class => [
            Listeners\RecordScheduledTasks::class.'@tickFinished',
        ],

        \Illuminate\Console\Events\ScheduledTaskStarting::class => [
            Listeners\RecordScheduledTasks::class.'@starting',
        ],

        \Illuminate\Console\Events\ScheduledTaskFinished::class => [
            Listeners\RecordScheduledTasks::class.'@finished',
        ],

        \Illuminate\Console\Events\ScheduledTaskFailed::class => [
            Listeners\RecordScheduledTasks::class.'@failed',
        ],

        \Illuminate\Console\Events\ScheduledTaskSkipped::class => [
            Listeners\RecordScheduledTasks::class.'@skipped',
        ],

        \Illuminate\Console\Events\ScheduledBackgroundTaskFinished::class => [
            Listeners\RecordScheduledTasks::class.'@backgroundFinished',
        ],

        Events\MasterSupervisorLooped::class => [
            Listeners\TrimRecentJobs::class,
            Listeners\TrimFailedJobs::class,
            Listeners\TrimMonitoredJobs::class,
            Listeners\ExpireSupervisors::class,
            Listeners\MonitorMasterSupervisorMemory::class,
            Listeners\RecordTrends::class,
        ],

        Events\SupervisorLooped::class => [
            Listeners\PruneTerminatingProcesses::class,
            Listeners\MonitorSupervisorMemory::class,
            Listeners\MonitorWaitTimes::class,
        ],

        Events\WorkerProcessRestarting::class => [
            //
        ],

        Events\SupervisorProcessRestarting::class => [
            //
        ],

        Events\LongWaitDetected::class => [
            Listeners\SendNotification::class,
        ],
    ];
}
