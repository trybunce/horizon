<?php

namespace Laravel\Horizon\Middleware;

use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Carbon;
use Laravel\Horizon\JobLogger;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Locks\LockStats;
use Laravel\Horizon\ReleaseReasons;
use Throwable;

trait RecordsOutcomes
{
    /**
     * Get the queue job of the given command.
     *
     * @param  mixed  $command
     * @return \Illuminate\Contracts\Queue\Job|null
     */
    protected function queueJob($command)
    {
        $job = $command->job ?? null;

        return $job instanceof Job ? $job : null;
    }

    /**
     * Get the payload of the queue job of the given command.
     *
     * @param  mixed  $command
     * @return \Laravel\Horizon\JobPayload|null
     */
    protected function payloadOf($command)
    {
        $job = $this->queueJob($command);

        return $job ? new JobPayload($job->getRawBody()) : null;
    }

    /**
     * Remember why the job of the given command is about to be released.
     *
     * @param  mixed  $command
     * @param  string  $reason
     * @param  array  $context
     * @return void
     */
    protected function expectRelease($command, $reason, array $context = [])
    {
        if ($payload = $this->payloadOf($command)) {
            $this->reasons()->set($payload->id(), $reason, $context);
        }
    }

    /**
     * Forget the release reason of the job of the given command, since it is about to run.
     *
     * @param  mixed  $command
     * @return void
     */
    protected function forgetRelease($command)
    {
        if ($payload = $this->payloadOf($command)) {
            $this->reasons()->pull($payload->id());
        }
    }

    /**
     * Get what happened to the job of the given command: released, deleted, failed, or null if nothing.
     *
     * @param  mixed  $command
     * @return string|null
     */
    protected function outcome($command)
    {
        $job = $this->queueJob($command);

        return match (true) {
            ! $job => null,
            $job->hasFailed() => 'failed',
            $job->isReleased() => 'released',
            $job->isDeleted() => 'deleted',
            default => null,
        };
    }

    /**
     * Count the given outcome for the given limit.
     *
     * @param  string  $type
     * @param  string  $name
     * @param  mixed  $command
     * @param  string  $outcome
     * @param  array  $config
     * @param  \Throwable|null  $exception
     * @return void
     */
    protected function countOutcome($type, $name, $command, $outcome, array $config, ?Throwable $exception = null)
    {
        rescue(fn () => Container::getInstance()->make(LockStats::class)->recordLimit(
            $type, (string) $name, $this->jobName($command), $outcome, $config, $exception
        ), report: false);
    }

    /**
     * Log a job of the given command that was dropped by the middleware.
     *
     * @param  mixed  $command
     * @param  string  $event
     * @param  string  $message
     * @param  array  $context
     * @return void
     */
    protected function logDropped($command, $event, $message, array $context = [])
    {
        if (! $payload = $this->payloadOf($command)) {
            return;
        }

        $job = $this->queueJob($command);

        Container::getInstance()->make(JobLogger::class)->job(
            'warning', $event, $payload, $job->getConnectionName(), $job->getQueue(), $message, $context
        );
    }

    /**
     * Get the name of the job of the given command.
     *
     * @param  mixed  $command
     * @return string
     */
    protected function jobName($command)
    {
        return method_exists($command, 'displayName') ? $command->displayName() : get_class($command);
    }

    /**
     * Get the given delay in seconds.
     *
     * @param  \DateTimeInterface|int|null  $delay
     * @return int|null
     */
    protected function seconds($delay)
    {
        return $delay instanceof DateTimeInterface
            ? max(0, $delay->getTimestamp() - Carbon::now()->getTimestamp())
            : $delay;
    }

    /**
     * Get the release reasons of the current worker.
     *
     * @return \Laravel\Horizon\ReleaseReasons
     */
    protected function reasons()
    {
        return Container::getInstance()->make(ReleaseReasons::class);
    }
}
