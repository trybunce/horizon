<?php

namespace Laravel\Horizon;

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Events\CallQueuedListener;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\UniqueLockDetails;
use RuntimeException;
use Throwable;

class UniqueLockReleaser
{
    /**
     * The container implementation.
     *
     * @var \Illuminate\Contracts\Container\Container
     */
    public $container;

    /**
     * Create a new unique lock releaser instance.
     *
     * @param  \Illuminate\Contracts\Container\Container  $container
     * @return void
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * Release the unique locks held by the jobs waiting on the given queue.
     *
     * Jobs that are running keep their locks, since their workers release them.
     *
     * @param  \Laravel\Horizon\RedisQueue  $connection
     * @param  string  $queue
     * @param  int  $chunk
     * @return void
     */
    public function releaseForQueue(RedisQueue $connection, $queue, $chunk = 500)
    {
        for ($start = 0; ! empty($payloads = $connection->readyPayloads($queue, $start, $start + $chunk - 1)); $start += $chunk) {
            $this->release($payloads);
        }

        for ($start = 0; ! empty($payloads = $connection->delayedPayloads($queue, $start, $start + $chunk - 1)); $start += $chunk) {
            $this->release($payloads);
        }
    }

    /**
     * Release the unique locks held by the given raw queue payloads.
     *
     * @param  iterable<string>  $payloads
     * @return void
     */
    public function release($payloads)
    {
        foreach ($payloads as $payload) {
            try {
                $this->releaseFor($payload);
            } catch (Throwable $e) {
                $this->reportFailure($payload, $e);
            }
        }
    }

    /**
     * Release the unique lock held by the given raw queue payload.
     *
     * @param  string  $payload
     * @return void
     */
    protected function releaseFor($payload)
    {
        $decoded = json_decode($payload, true);

        if (! is_string($decoded['data']['command'] ?? null) ||
            ! $this->mightBeUnique($decoded['data']['commandName'] ?? null)) {
            return;
        }

        $command = $this->unserializeCommand($decoded['data']['command']);

        if (! $this->shouldBeUnique($command)) {
            return;
        }

        // Jobs that are unique until processing gave up their lock when they first started...
        if (($decoded['attempts'] ?? 0) > 0 && $this->shouldBeUniqueUntilProcessing($command)) {
            return;
        }

        (new UniqueLock($this->container->make(Cache::class)))->release($command);

        $record = rescue(fn () => $this->container->make(UniqueLockDetails::class)->fromPayload($decoded), report: false);

        $owner = $record['owner'] ?? $command->uniqueLockOwner ?? null;

        $key = $this->container->make(UniqueLockDetails::class)->key($command);

        $this->container->make(LockIndex::class)->forget($key, $owner ?: null);
    }

    /**
     * Determine if the given command class might hold a unique lock.
     *
     * @param  string|null  $class
     * @return bool
     */
    protected function mightBeUnique($class)
    {
        if (! is_string($class) || ! class_exists($class)) {
            return true;
        }

        return is_a($class, ShouldBeUnique::class, true) ||
            is_a($class, CallQueuedListener::class, true);
    }

    /**
     * Unserialize the given command, decrypting it first if it was encrypted.
     *
     * @param  string  $command
     * @return mixed
     *
     * @throws \RuntimeException
     */
    protected function unserializeCommand($command)
    {
        if (str_starts_with($command, 'O:')) {
            return unserialize($command);
        }

        if ($this->container->bound(Encrypter::class)) {
            return unserialize($this->container->make(Encrypter::class)->decrypt($command));
        }

        throw new RuntimeException('Unable to extract job payload.');
    }

    /**
     * Determine if the given command holds a unique lock.
     *
     * @param  mixed  $command
     * @return bool
     */
    protected function shouldBeUnique($command)
    {
        return $command instanceof ShouldBeUnique ||
            ($command instanceof CallQueuedListener &&
             method_exists($command, 'shouldBeUnique') &&
             $command->shouldBeUnique());
    }

    /**
     * Determine if the given command only holds its unique lock until it is processed.
     *
     * @param  mixed  $command
     * @return bool
     */
    protected function shouldBeUniqueUntilProcessing($command)
    {
        return $command instanceof ShouldBeUniqueUntilProcessing ||
            ($command instanceof CallQueuedListener &&
             method_exists($command, 'shouldBeUniqueUntilProcessing') &&
             $command->shouldBeUniqueUntilProcessing());
    }

    /**
     * Report that the unique lock of the given payload could not be released.
     *
     * @param  string  $payload
     * @param  \Throwable  $e
     * @return void
     */
    protected function reportFailure($payload, Throwable $e)
    {
        $decoded = json_decode($payload, true);

        $id = $decoded['uuid'] ?? $decoded['id'] ?? 'unknown';

        $this->container->make(JobLogger::class)->log(
            'warning', "[job:{$id}] Unable to release the unique lock of the job: {$e->getMessage()}", [
                'event' => 'unique_lock_not_released',
                'job_id' => $id,
                'job' => $decoded['displayName'] ?? null,
                'exception' => get_class($e),
            ]
        );
    }
}
