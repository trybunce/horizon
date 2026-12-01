<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\RedisJob;
use Laravel\Horizon\JobLogger;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Locks\CacheLocks;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\UniqueLockDetails;
use RuntimeException;
use Throwable;

class ReleaseStrandedUniqueLock
{
    /**
     * The container implementation.
     *
     * @var \Illuminate\Contracts\Container\Container
     */
    public $container;

    /**
     * The job logger instance.
     *
     * @var \Laravel\Horizon\JobLogger
     */
    public $logger;

    /**
     * The unique lock details instance.
     *
     * @var \Laravel\Horizon\Locks\UniqueLockDetails
     */
    public $details;

    /**
     * The lock index instance.
     *
     * @var \Laravel\Horizon\Locks\LockIndex
     */
    public $index;

    /**
     * Create a new listener instance.
     *
     * @param  \Illuminate\Contracts\Container\Container  $container
     * @param  \Laravel\Horizon\JobLogger  $logger
     * @param  \Laravel\Horizon\Locks\UniqueLockDetails  $details
     * @param  \Laravel\Horizon\Locks\LockIndex  $index
     * @return void
     */
    public function __construct(Container $container, JobLogger $logger, UniqueLockDetails $details, LockIndex $index)
    {
        $this->container = $container;
        $this->logger = $logger;
        $this->details = $details;
        $this->index = $index;
    }

    /**
     * Release the unique lock a failed job still holds.
     *
     * Laravel keeps the lock of a job that is unique until processing when it fails before it runs,
     * e.g. when it is picked up after its retryUntil() deadline. Without an expiry, it is never freed.
     *
     * @param  \Illuminate\Queue\Events\JobFailed  $event
     * @return void
     */
    public function handle(JobFailed $event)
    {
        if (! $event->job instanceof RedisJob) {
            return;
        }

        $payload = new JobPayload($event->job->getReservedJob());

        try {
            $lock = $this->lockFor($payload);
        } catch (Throwable) {
            if (is_a($payload->commandName(), ShouldBeUniqueUntilProcessing::class, true)) {
                $this->stranded($event, $payload, ['key' => null, 'id' => null], 'unserializable');
            }

            return;
        }

        if ($lock) {
            $this->release($event, $payload, $lock);
        }
    }

    /**
     * Release the given lock if the failed job still owns it.
     *
     * @param  \Illuminate\Queue\Events\JobFailed  $event
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @param  array  $lock
     * @return void
     */
    protected function release(JobFailed $event, JobPayload $payload, array $lock)
    {
        try {
            $cache = CacheLocks::store($lock['store'] ?? null);

            $holder = CacheLocks::owner($cache, $lock['key']);

            // The lock expired, was released, or now belongs to a newer dispatch...
            if ($holder === null || ($lock['owner'] !== null && $holder !== $lock['owner'])) {
                $this->index->forget($lock['key'], $lock['owner']);

                return;
            }

            if ($lock['owner'] === null) {
                if ($lock['until_processing'] ?? false) {
                    $this->stranded($event, $payload, $lock, 'no_owner');
                }

                return;
            }

            if (! config('horizon.release_stranded_unique_locks', true)) {
                $this->stranded($event, $payload, $lock, 'disabled');

                return;
            }

            if (! CacheLocks::release($cache, $lock['key'], $lock['owner'])) {
                throw new RuntimeException('The lock was not released.');
            }

            $this->index->forget($lock['key'], $lock['owner']);
        } catch (Throwable) {
            $this->stranded($event, $payload, $lock, 'release_failed');

            return;
        }

        $this->logger->job(
            'info', 'unique_lock.released_after_failure', $payload, $event->connectionName, $event->job->getQueue(),
            "failed while still holding its unique lock [{$lock['key']}], which was released",
            $this->context($lock)
        );
    }

    /**
     * Get the unique lock of the given failed job, preferring the one recorded at dispatch.
     *
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return array|null
     *
     * @throws \Throwable
     */
    protected function lockFor(JobPayload $payload)
    {
        $recorded = $payload->decoded['uniqueLock'] ?? null;

        if (is_array($recorded) && is_string($recorded['key'] ?? null)) {
            return $recorded;
        }

        $class = $payload->commandName();

        if (is_string($class) && class_exists($class) &&
            ! is_a($class, ShouldBeUnique::class, true) && ! is_a($class, CallQueuedListener::class, true)) {
            return null;
        }

        return $this->details->forCommand($this->command($payload));
    }

    /**
     * Unserialize the command of the given payload, decrypting it first if it was encrypted.
     *
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return mixed
     *
     * @throws \RuntimeException
     */
    protected function command(JobPayload $payload)
    {
        $command = $payload->decoded['data']['command'] ?? null;

        if (! is_string($command)) {
            return null;
        }

        if (! str_starts_with($command, 'O:')) {
            if (! $this->container->bound(Encrypter::class)) {
                throw new RuntimeException('Unable to extract job payload.');
            }

            $command = $this->container->make(Encrypter::class)->decrypt($command);
        }

        $command = unserialize($command);

        if ($command instanceof \__PHP_Incomplete_Class) {
            throw new RuntimeException('Job is incomplete class.');
        }

        return $command;
    }

    /**
     * Log that the failed job still holds its unique lock.
     *
     * @param  \Illuminate\Queue\Events\JobFailed  $event
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @param  array  $lock
     * @param  string  $detail
     * @return void
     */
    protected function stranded(JobFailed $event, JobPayload $payload, array $lock, $detail)
    {
        $this->logger->job(
            'warning', 'unique_lock.stranded', $payload, $event->connectionName, $event->job->getQueue(),
            'failed but its unique lock'.($lock['key'] ? " [{$lock['key']}]" : '')." may still be held (detail={$detail})",
            array_merge($this->context($lock), ['detail' => $detail])
        );
    }

    /**
     * Get the log context of the given lock.
     *
     * @param  array  $lock
     * @return array
     */
    protected function context(array $lock)
    {
        return ['lock' => $lock['key'] ?? null, 'unique_id' => $lock['id'] ?? null];
    }
}
