<?php

namespace Laravel\Horizon\Locks;

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\Carbon;
use ReflectionClass;
use Throwable;

class UniqueLockDetails
{
    /**
     * The container implementation.
     *
     * @var \Illuminate\Contracts\Container\Container
     */
    public $container;

    /**
     * Create a new unique lock details instance.
     *
     * @param  \Illuminate\Contracts\Container\Container  $container
     * @return void
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * Describe the unique lock the given job took while being dispatched.
     *
     * Returns null when the job is not unique, or when the lock was not taken by this dispatch.
     *
     * @param  mixed  $job
     * @return array|null
     */
    public function forDispatch($job)
    {
        try {
            if (! is_object($job) || ! $this->shouldBeUnique($job)) {
                return null;
            }

            $details = $this->describe($job);

            $details['owner'] = $this->ownerTakenByDispatch($job, $details);

            return $details['owner'] === null ? null : $details;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Describe the unique lock of the given command, using the owner the command carries.
     *
     * @param  mixed  $command
     * @return array|null
     */
    public function forCommand($command)
    {
        if (! is_object($command) || ! $this->shouldBeUnique($command)) {
            return null;
        }

        $owner = $command->uniqueLockOwner ?? null;

        return array_merge($this->describe($command), [
            'owner' => is_string($owner) && $owner !== '' ? $owner : null,
        ]);
    }

    /**
     * Describe the unique lock of the given job.
     *
     * @param  mixed  $job
     * @return array
     */
    protected function describe($job)
    {
        $uniqueId = method_exists($job, 'uniqueId') ? $job->uniqueId() : ($job->uniqueId ?? '');

        return [
            'key' => UniqueLock::getKey($job),
            'id' => (string) $uniqueId,
            'owner' => null,
            'store' => $this->storeName($job),
            'for' => (int) $this->uniqueFor($job),
            'until_processing' => $this->shouldBeUniqueUntilProcessing($job),
            'at' => Carbon::now()->getTimestamp(),
        ];
    }

    /**
     * Get the owner of the lock the given job took while being dispatched.
     *
     * @param  mixed  $job
     * @param  array  $details
     * @return string|null
     */
    protected function ownerTakenByDispatch($job, array $details)
    {
        // Laravel 13.24+ stores the owner on jobs using the Queueable trait...
        if (property_exists($job, 'uniqueLockOwner')) {
            $owner = $job->uniqueLockOwner;

            if (is_string($owner) && $owner !== '') {
                return $owner;
            }
        }

        // Otherwise, the context shows the lock was just taken by the pending dispatch...
        if (! $this->container->bound(ContextRepository::class) ||
            $this->container->make(ContextRepository::class)->getHidden('laravel_unique_job_key') !== $details['key']) {
            return null;
        }

        return CacheLocks::owner(CacheLocks::store($details['store']), $details['key']);
    }

    /**
     * Get the name of the cache store holding the lock of the given job, null for the default store.
     *
     * @param  mixed  $job
     * @return string|null
     */
    protected function storeName($job)
    {
        $cache = method_exists($job, 'uniqueVia') ? $job->uniqueVia() : null;

        $name = $cache && method_exists($cache, 'getName') ? $cache->getName() : null;

        return $name === config('cache.default') ? null : $name;
    }

    /**
     * Get the number of seconds the lock of the given job is held for, 0 for no expiry.
     *
     * @param  mixed  $job
     * @return int
     */
    protected function uniqueFor($job)
    {
        if (method_exists($job, 'uniqueFor')) {
            return $job->uniqueFor() ?? 0;
        }

        if (isset($job->uniqueFor)) {
            return $job->uniqueFor;
        }

        if (class_exists($attribute = 'Illuminate\Queue\Attributes\UniqueFor')) {
            foreach ((new ReflectionClass($job))->getAttributes($attribute) as $instance) {
                return $instance->newInstance()->uniqueFor;
            }
        }

        return 0;
    }

    /**
     * Determine if the given job holds a unique lock.
     *
     * @param  mixed  $job
     * @return bool
     */
    public function shouldBeUnique($job)
    {
        return $job instanceof ShouldBeUnique ||
            ($job instanceof CallQueuedListener &&
             method_exists($job, 'shouldBeUnique') &&
             $job->shouldBeUnique());
    }

    /**
     * Determine if the given job only holds its unique lock until it is processed.
     *
     * @param  mixed  $job
     * @return bool
     */
    public function shouldBeUniqueUntilProcessing($job)
    {
        return $job instanceof ShouldBeUniqueUntilProcessing ||
            ($job instanceof CallQueuedListener &&
             method_exists($job, 'shouldBeUniqueUntilProcessing') &&
             $job->shouldBeUniqueUntilProcessing());
    }
}
