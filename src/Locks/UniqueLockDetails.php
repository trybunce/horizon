<?php

namespace Laravel\Horizon\Locks;

use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\Carbon;
use ReflectionClass;
use ReflectionMethod;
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
    public function describe($job)
    {
        $uniqueId = method_exists($job, 'uniqueId') ? $job->uniqueId() : ($job->uniqueId ?? '');

        return [
            'key' => $this->key($job),
            'id' => (string) $uniqueId,
            'owner' => null,
            'store' => $this->storeName($job),
            'for' => (int) $this->uniqueFor($job),
            'until_processing' => $this->shouldBeUniqueUntilProcessing($job),
            'encrypted' => $job instanceof ShouldBeEncrypted || (isset($job->shouldBeEncrypted) && $job->shouldBeEncrypted),
            'at' => Carbon::now()->getTimestamp(),
        ];
    }

    /**
     * Get the cache key of the unique lock of the given job.
     *
     * Laravel 10 builds the key in a protected method of the unique lock, so it is called on a lock instance.
     *
     * @param  mixed  $job
     * @return string
     */
    public function key($job)
    {
        if (is_callable([UniqueLock::class, 'getKey'])) {
            return UniqueLock::getKey($job);
        }

        return (new ReflectionMethod(UniqueLock::class, 'getKey'))->invoke(
            new UniqueLock($this->container->make(Cache::class)), $job
        );
    }

    /**
     * Prepare the given lock for the job payload, encrypting it when the job is encrypted.
     *
     * The unique ID and the lock key often hold personal data, so encrypted jobs never store them in plain text.
     *
     * @param  array  $lock
     * @return array|string|null
     */
    public function seal(array $lock)
    {
        if (! $lock['encrypted']) {
            return $lock;
        }

        try {
            return $this->container->make(Encrypter::class)->encryptString(json_encode($lock));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Get the unique lock recorded on the given decoded payload at dispatch, decrypting it if needed.
     *
     * @param  array  $payload
     * @return array|null
     *
     * @throws \Illuminate\Contracts\Encryption\DecryptException
     */
    public function fromPayload(array $payload)
    {
        $lock = $payload['uniqueLock'] ?? null;

        if (is_string($lock)) {
            $lock = json_decode($this->container->make(Encrypter::class)->decryptString($lock), true);
        }

        return is_array($lock) && is_string($lock['key'] ?? null) ? $lock : null;
    }

    /**
     * Get the unique ID of the given lock as it may be shown, hiding the ID of encrypted jobs.
     *
     * @param  array  $lock
     * @return string|null
     */
    public static function displayId(array $lock)
    {
        return ($lock['encrypted'] ?? false) ? '[encrypted]' : ($lock['id'] ?? null);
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
