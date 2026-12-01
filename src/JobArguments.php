<?php

namespace Laravel\Horizon;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Collection;
use Laravel\SerializableClosure\SerializableClosure;
use ReflectionObject;
use ReflectionProperty;
use UnitEnum;

class JobArguments
{
    /**
     * The properties the queue uses to process a job, which are never job arguments.
     *
     * @var array
     */
    public static $queueProperties = [
        'afterCommit', 'backoff', 'batchId', 'broadcastQueue', 'chainCatchCallbacks',
        'chainConnection', 'chainQueue', 'chained', 'connection', 'countCrashesAsExceptions',
        'debounceFor', 'debounceId', 'debounceOwner', 'deduplicator', 'delay',
        'deleteWhenMissingModels', 'failOnTimeout', 'fakeBatch', 'job', 'maxExceptions',
        'messageGroup', 'middleware', 'queue', 'retryUntil', 'shouldBeEncrypted', 'socket',
        'timeout', 'tries', 'uniqueFor', 'uniqueId', 'uniqueLockOwner',
    ];

    /**
     * The argument names that are hidden when no list has been configured.
     *
     * @var array
     */
    public static $defaultHidden = [
        'password', 'secret', 'token', 'api_key', 'apikey', 'authorization',
        'credit_card', 'card_number', 'cvv', 'private_key', 'pass', 'pwd',
        'credential', 'bearer', 'cookie', 'session', 'auth', 'access_key', 'signing_key',
    ];

    /**
     * The normalized names that hide an argument's value.
     *
     * @var array
     */
    protected $hidden;

    /**
     * The job properties that are not captured.
     *
     * @var array
     */
    protected $ignored;

    /**
     * The maximum nesting depth of a captured value.
     *
     * @var int
     */
    protected $maxDepth;

    /**
     * The maximum number of items captured per array.
     *
     * @var int
     */
    protected $maxItems;

    /**
     * The maximum number of characters captured per string.
     *
     * @var int
     */
    protected $maxString;

    /**
     * The maximum number of bytes of the encoded arguments.
     *
     * @var int
     */
    protected $maxLength;

    /**
     * The objects currently being captured, keyed by object ID.
     *
     * @var array
     */
    protected $capturing = [];

    /**
     * Create a new job arguments instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->hidden = collect(config('horizon.job_arguments.hidden') ?? static::$defaultHidden)
            ->map(fn ($name) => static::normalizeName($name))
            ->filter()
            ->values()
            ->all();

        $this->ignored = (array) config('horizon.job_arguments.ignored', []);

        $maxDepth = (int) config('horizon.job_arguments.max_depth', 4);

        $this->maxDepth = min($maxDepth > 0 ? $maxDepth : 20, 20);
        $this->maxItems = (int) config('horizon.job_arguments.max_items', 25);
        $this->maxString = (int) config('horizon.job_arguments.max_string', 200);
        $this->maxLength = (int) config('horizon.job_arguments.max_length', 4096);
    }

    /**
     * Capture the arguments of the given job.
     *
     * @param  mixed  $job
     * @return array|null
     */
    public static function for($job)
    {
        if (! config('horizon.job_arguments.enabled', true) ||
            ! is_object($job) ||
            static::shouldBeEncrypted($job)) {
            return null;
        }

        return rescue(fn () => (new static)->capture($job));
    }

    /**
     * Determine if the given job is encrypted on the queue.
     *
     * @param  object  $job
     * @return bool
     */
    protected static function shouldBeEncrypted($job)
    {
        return $job instanceof ShouldBeEncrypted ||
            (isset($job->shouldBeEncrypted) && $job->shouldBeEncrypted);
    }

    /**
     * Capture the arguments of the given job.
     *
     * @param  object  $job
     * @return array
     */
    public function capture($job)
    {
        return $this->limitLength(
            $this->normalizeArray($this->argumentsFor($job), 0)
        );
    }

    /**
     * Get the raw arguments of the given job, unwrapping framework jobs.
     *
     * @param  object  $job
     * @return array
     */
    protected function argumentsFor($job)
    {
        return match (true) {
            $job instanceof BroadcastEvent => $this->properties($job->event),
            $job instanceof CallQueuedListener => $this->listenerArguments($job),
            $job instanceof SendQueuedMailable => $this->properties($job->mailable),
            $job instanceof SendQueuedNotifications => $this->properties($job->notification) + [
                'notifiables' => collect($job->notifiables)->map(fn ($notifiable) => [
                    'class' => get_class($notifiable),
                    'key' => $notifiable instanceof Model ? $notifiable->getKey() : null,
                ])->all(),
            ],
            default => $this->properties($job),
        };
    }

    /**
     * Get the raw arguments of the given queued listener.
     *
     * @param  \Illuminate\Events\CallQueuedListener  $job
     * @return array
     */
    protected function listenerArguments(CallQueuedListener $job)
    {
        $event = $job->data[0] ?? null;

        return count($job->data) === 1 && is_object($event) && ! $event instanceof Model
            ? $this->properties($event)
            : $job->data;
    }

    /**
     * Get the property values of the given job object, keyed by name.
     *
     * Every visibility is read, as these properties are serialized into the job payload.
     *
     * @param  object  $object
     * @return array
     */
    protected function properties($object)
    {
        $properties = [];
        $seen = [];
        $class = new ReflectionObject($object);

        do {
            foreach ($class->getProperties() as $property) {
                if (isset($seen[$name = $property->getName()]) || $property->isStatic()) {
                    continue;
                }

                $seen[$name] = true;

                if ($property->isInitialized($object) && ! $this->isQueueProperty($property)) {
                    $properties[$name] = $property->getValue($object);
                }
            }
        } while ($class = $class->getParentClass());

        return $properties;
    }

    /**
     * Get the public property values of the given nested object, keyed by name.
     *
     * Private, protected and hooked properties are never read, as nested objects such as
     * HTTP clients may keep credentials in them under names the hidden list does not cover.
     *
     * @param  object  $object
     * @return array
     */
    protected function publicProperties($object)
    {
        $properties = [];

        foreach ((new ReflectionObject($object))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() ||
                (method_exists($property, 'hasHooks') && $property->hasHooks()) ||
                ! $property->isInitialized($object)) {
                continue;
            }

            $properties[$property->getName()] = $property->getValue($object);
        }

        return $properties;
    }

    /**
     * Determine if the given job property is used by the queue rather than the job.
     *
     * @param  \ReflectionProperty  $property
     * @return bool
     */
    protected function isQueueProperty(ReflectionProperty $property)
    {
        return str_starts_with($property->getDeclaringClass()->getName(), 'Illuminate\\') ||
            in_array($property->getName(), static::$queueProperties, true) ||
            in_array($property->getName(), $this->ignored, true);
    }

    /**
     * Normalize the given value for storage.
     *
     * @param  mixed  $value
     * @param  int  $depth
     * @return mixed
     */
    protected function normalize($value, $depth)
    {
        return match (true) {
            is_null($value), is_bool($value), is_int($value) => $value,
            is_float($value) => is_finite($value) ? $value : (string) $value,
            is_string($value) => $this->limitString($value),
            $value instanceof Model => [
                'class' => get_class($value),
                'key' => $this->normalize($value->getKey(), $depth),
            ],
            $value instanceof BackedEnum => $this->normalize($value->value, $depth),
            $value instanceof UnitEnum => $value->name,
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
            $value instanceof Closure, $value instanceof SerializableClosure => '[closure]',
            is_array($value), is_object($value) => $this->normalizeNested($value, $depth),
            default => '['.get_debug_type($value).']',
        };
    }

    /**
     * Normalize the given array or object, respecting the depth limit.
     *
     * @param  array|object  $value
     * @param  int  $depth
     * @return array|string
     */
    protected function normalizeNested($value, $depth)
    {
        if ($depth >= $this->maxDepth) {
            return is_array($value) ? '[array]' : '['.get_class($value).']';
        }

        if (is_array($value)) {
            return $this->normalizeArray($value, $depth);
        }

        if (isset($this->capturing[$id = spl_object_id($value)])) {
            return '[recursion]';
        }

        $this->capturing[$id] = true;

        try {
            $items = $value instanceof Collection ? $value->all() : $this->publicProperties($value);

            return $items === [] && ! $value instanceof Collection
                ? ['class' => get_class($value)]
                : $this->normalizeArray($items, $depth);
        } finally {
            unset($this->capturing[$id]);
        }
    }

    /**
     * Normalize the items of the given array, masking hidden values.
     *
     * @param  array  $items
     * @param  int  $depth
     * @return array
     */
    protected function normalizeArray(array $items, $depth)
    {
        $result = [];

        foreach ($items as $key => $value) {
            if ($this->maxItems > 0 && count($result) === $this->maxItems) {
                $result['...'] = count($items) - $this->maxItems;

                break;
            }

            $key = is_string($key) ? mb_scrub($key, 'UTF-8') : $key;

            $result[$key] = $this->isHidden($key) ? '[hidden]' : $this->normalize($value, $depth + 1);
        }

        return $result;
    }

    /**
     * Determine if the value of the argument with the given name should be hidden.
     *
     * Both the name and the hidden entries are compared in lower case with every
     * character that is not a letter or digit removed, so "credit_card" hides
     * "creditCard", "Credit-Card" and "customer_credit_card_number" alike.
     *
     * @param  string|int  $name
     * @return bool
     */
    public function isHidden($name)
    {
        $name = static::normalizeName($name);

        if ($name === null) {
            return true;
        }

        foreach ($this->hidden as $hidden) {
            if (str_contains($name, $hidden)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize the given argument name for loose comparisons.
     *
     * @param  mixed  $name
     * @return string|null
     */
    public static function normalizeName($name)
    {
        $name = preg_replace('/[^\p{L}\p{N}]+/u', '', (string) $name);

        return $name === null ? null : mb_strtolower($name, 'UTF-8');
    }

    /**
     * Limit the length of the given string.
     *
     * @param  string  $value
     * @return string
     */
    protected function limitString($value)
    {
        $value = mb_scrub($value, 'UTF-8');

        return $this->maxString > 0 && mb_strlen($value, 'UTF-8') > $this->maxString
            ? mb_substr($value, 0, $this->maxString, 'UTF-8').'...'
            : $value;
    }

    /**
     * Drop the trailing arguments that do not fit in the maximum encoded length.
     *
     * @param  array  $arguments
     * @return array
     */
    protected function limitLength(array $arguments)
    {
        if ($this->maxLength <= 0 || strlen(json_encode($arguments)) <= $this->maxLength) {
            return $arguments;
        }

        $result = [];

        foreach ($arguments as $name => $value) {
            if (strlen(json_encode($result + [$name => $value, '__truncated' => true])) > $this->maxLength) {
                break;
            }

            $result[$name] = $value;
        }

        return $result + ['__truncated' => true];
    }
}
