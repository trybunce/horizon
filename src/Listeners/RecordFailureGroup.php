<?php

namespace Laravel\Horizon\Listeners;

use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Events\JobFailed;
use Laravel\Horizon\FailureFingerprint;
use Laravel\Horizon\JobLogger;
use Throwable;

class RecordFailureGroup
{
    /**
     * The failure group repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\FailureGroupRepository
     */
    public $groups;

    /**
     * The job logger instance.
     *
     * @var \Laravel\Horizon\JobLogger
     */
    public $logger;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Contracts\FailureGroupRepository  $groups
     * @param  \Laravel\Horizon\JobLogger  $logger
     * @return void
     */
    public function __construct(FailureGroupRepository $groups, JobLogger $logger)
    {
        $this->groups = $groups;
        $this->logger = $logger;
    }

    /**
     * Add the failed job to the group of jobs that failed the same way, logging a new or reopened group.
     *
     * A problem grouping the failure is reported but never stops the failure from being handled.
     *
     * @param  \Laravel\Horizon\Events\JobFailed  $event
     * @return void
     */
    public function handle(JobFailed $event)
    {
        if (! config('horizon.failure_groups.enabled', true) || ! $event->exception instanceof Throwable) {
            return;
        }

        rescue(function () use ($event) {
            $fingerprint = FailureFingerprint::for($event->payload->displayName(), $event->exception);

            $outcome = $this->groups->record($fingerprint, $event->payload->id(), $event->queue);

            if ($outcome === 'new') {
                $this->log($event, $fingerprint, 'failure_group.new', 'started the new failure group');
            } elseif ($outcome === 'regressed') {
                $this->log($event, $fingerprint, 'failure_group.regressed', 'reopened the resolved failure group');
            }
        });
    }

    /**
     * Log a change of the failure group of the given failed job.
     *
     * @param  \Laravel\Horizon\Events\JobFailed  $event
     * @param  \Laravel\Horizon\FailureFingerprint  $fingerprint
     * @param  string  $name
     * @param  string  $message
     * @return void
     */
    protected function log(JobFailed $event, FailureFingerprint $fingerprint, $name, $message)
    {
        $this->logger->job(
            'warning', $name, $event->payload, $event->connectionName, $event->queue,
            "{$message} [{$fingerprint->hash}] (".class_basename($fingerprint->exception).')',
            ['fingerprint' => $fingerprint->hash, 'exception' => $fingerprint->exception, 'message' => $fingerprint->message]
        );
    }
}
