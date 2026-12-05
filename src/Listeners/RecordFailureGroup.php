<?php

namespace Laravel\Horizon\Listeners;

use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Events\JobFailed;
use Laravel\Horizon\FailureFingerprint;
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
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Contracts\FailureGroupRepository  $groups
     * @return void
     */
    public function __construct(FailureGroupRepository $groups)
    {
        $this->groups = $groups;
    }

    /**
     * Add the failed job to the group of jobs that failed the same way.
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

        rescue(fn () => $this->groups->record(
            FailureFingerprint::for($event->payload->displayName(), $event->exception),
            $event->payload->id(),
            $event->queue
        ));
    }
}
