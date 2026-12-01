<?php

namespace Laravel\Horizon;

use Closure;
use DateTimeZone;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\MetricsRepository;
use ReflectionFunction;
use Throwable;

class ScheduledTask
{
    /**
     * Get the stable ID of the given task.
     *
     * The ID is the same on every server running the same schedule, as it is built from
     * the command or description, the cron expression and the timezone of the task.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @return string
     */
    public static function id(Event $event)
    {
        return substr(sha1(implode('|', [
            static::identity($event), $event->expression, static::timezone($event),
        ])), 0, 16);
    }

    /**
     * Describe the given task for storage.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @return array
     */
    public static function describe(Event $event)
    {
        return [
            'id' => static::id($event),
            'name' => static::name($event),
            'type' => static::type($event),
            'command' => $event instanceof CallbackEvent ? null : static::command($event),
            'description' => is_string($event->description) ? $event->description : null,
            'expression' => $event->expression,
            'timezone' => static::timezone($event),
            'repeat_seconds' => $event->repeatSeconds ?? null,
            'flags' => [
                'without_overlapping' => (bool) $event->withoutOverlapping,
                'on_one_server' => (bool) $event->onOneServer,
                'run_in_background' => (bool) $event->runInBackground,
                'even_in_maintenance_mode' => (bool) $event->evenInMaintenanceMode,
                'environments' => array_values((array) $event->environments),
            ],
        ];
    }

    /**
     * Get the type of the given task: "command", "shell", "job" or "closure".
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @return string
     */
    public static function type(Event $event)
    {
        if (! $event instanceof CallbackEvent) {
            return str_starts_with(static::command($event), 'php artisan ') ? 'command' : 'shell';
        }

        return array_key_exists('job', static::scheduledJob($event)) ? 'job' : 'closure';
    }

    /**
     * Get the name of the given task: its description, else its command or callback.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @return string
     */
    public static function name(Event $event)
    {
        if (is_string($event->description) && $event->description !== '') {
            return $event->description;
        }

        return $event instanceof CallbackEvent
            ? static::callbackName($event)
            : static::command($event);
    }

    /**
     * Get the command of the given task, with the PHP and Artisan binaries shown as "php" and "artisan".
     *
     * Laravel 11.36+ normalizes the command itself; older versions only do so when listing the schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @return string
     */
    public static function command(Event $event)
    {
        $command = $event->command ?? '';

        if (method_exists(Event::class, 'normalizeCommand')) {
            return Event::normalizeCommand($command);
        }

        return str_replace([Application::phpBinary(), Application::artisanBinary()], [
            'php', preg_replace("#['\"]#", '', Application::artisanBinary()),
        ], $command);
    }

    /**
     * Get the name of the timezone the task's expression is evaluated in.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @return string
     */
    public static function timezone(Event $event)
    {
        if ($event->timezone instanceof DateTimeZone) {
            return $event->timezone->getName();
        }

        return $event->timezone ?: date_default_timezone_get();
    }

    /**
     * Find the task with the given ID in the given schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @param  string  $id
     * @return \Illuminate\Console\Scheduling\Event|null
     */
    public static function find(Schedule $schedule, $id)
    {
        foreach ($schedule->events() as $event) {
            if (static::id($event) === $id) {
                return $event;
            }
        }

        return null;
    }

    /**
     * Get the callback of the given callback task.
     *
     * @param  \Illuminate\Console\Scheduling\CallbackEvent  $event
     * @return mixed
     */
    public static function callback(CallbackEvent $event)
    {
        return (fn () => $this->callback)->call($event);
    }

    /**
     * Get the variables of the closure that "Schedule::job()" creates, if it created the task's callback.
     *
     * @param  \Illuminate\Console\Scheduling\CallbackEvent  $event
     * @return array
     */
    public static function scheduledJob(CallbackEvent $event)
    {
        $callback = static::callback($event);

        if (! $callback instanceof Closure) {
            return [];
        }

        $reflection = new ReflectionFunction($callback);

        return $reflection->getClosureScopeClass()?->getName() === Schedule::class
            ? $reflection->getStaticVariables()
            : [];
    }

    /**
     * Determine if the runs of the given task are measured like jobs.
     *
     * Commands, shell commands and named callbacks are, under their name. Tasks that dispatch a
     * job are measured as that job already, and unnamed closures have no name to measure under.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @return bool
     */
    public static function measurable(Event $event)
    {
        return match (static::type($event)) {
            'command', 'shell' => true,
            'closure' => is_string($event->description) && $event->description !== '',
            default => false,
        };
    }

    /**
     * Count a run of the given task in its metrics: a success with its runtime, or a failure.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @param  bool  $succeeded
     * @param  float|null  $seconds
     * @return void
     */
    public static function measure(Event $event, $succeeded, $seconds = null)
    {
        $metrics = app(MetricsRepository::class);

        if (! static::measurable($event) || ! method_exists($metrics, 'incrementTask')) {
            return;
        }

        $succeeded
            ? $metrics->incrementTask(static::name($event), round((float) $seconds * 1000, 2))
            : $metrics->incrementTaskCounter(static::name($event), 'failed');
    }

    /**
     * Describe the given exception of a task for storage.
     *
     * @param  \Throwable  $exception
     * @return string
     */
    public static function exception(Throwable $exception)
    {
        return Str::limit(get_class($exception).': '.$exception->getMessage(), 1000);
    }

    /**
     * Get the value that identifies the given task, apart from its timing.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @return string
     */
    protected static function identity(Event $event)
    {
        if (! $event instanceof CallbackEvent) {
            return static::command($event);
        }

        return is_string($event->description) && $event->description !== ''
            ? $event->description
            : static::callbackName($event);
    }

    /**
     * Get a name for the callback of the given task.
     *
     * Unnamed closures are told apart by the file and line they are defined on.
     *
     * @param  \Illuminate\Console\Scheduling\CallbackEvent  $event
     * @return string
     */
    protected static function callbackName(CallbackEvent $event)
    {
        $callback = static::callback($event);

        if (is_string($callback)) {
            return $callback;
        }

        if (is_array($callback)) {
            return (is_object($callback[0]) ? get_class($callback[0]) : $callback[0]).'@'.($callback[1] ?? '__invoke');
        }

        if (! $callback instanceof Closure) {
            return get_class($callback);
        }

        $reflection = new ReflectionFunction($callback);

        if (! $reflection->getFileName()) {
            return 'Closure';
        }

        return 'Closure at '.Str::after($reflection->getFileName(), base_path().DIRECTORY_SEPARATOR).':'.$reflection->getStartLine();
    }
}
