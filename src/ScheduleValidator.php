<?php

namespace Laravel\Horizon;

use Cron\CronExpression;
use DateTimeZone;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;
use Throwable;

class ScheduleValidator
{
    /**
     * Get the problems of the given schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return array<int, string>
     */
    public function problems(Schedule $schedule)
    {
        $events = $schedule->events();

        $problems = [];

        foreach ($events as $event) {
            array_push($problems, ...$this->problemsOf($event));
        }

        foreach (collect($events)->groupBy(fn ($event) => ScheduledTask::id($event)) as $twins) {
            if ($twins->count() > 1) {
                $problems[] = sprintf(
                    'Task [%s] is scheduled %d times with the same %s, cron expression and timezone, so they cannot be told apart.',
                    ScheduledTask::name($twins->first()), $twins->count(), $twins->first() instanceof CallbackEvent ? 'name' : 'command'
                );
            }
        }

        return $problems;
    }

    /**
     * Get the problems of the given task.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @return array<int, string>
     */
    protected function problemsOf(Event $event)
    {
        $name = ScheduledTask::name($event);

        $problems = [];

        if (! CronExpression::isValidExpression($event->expression)) {
            $problems[] = "Task [{$name}] has an invalid cron expression [{$event->expression}].";
        }

        if (! $this->isValidTimezone($timezone = ScheduledTask::timezone($event))) {
            $problems[] = "Task [{$name}] has an invalid timezone [{$timezone}].";
        }

        $type = ScheduledTask::type($event);

        if ($type === 'command' && ! $this->commandExists($command = $this->commandName($event))) {
            $problems[] = "Task [{$name}] runs an unknown Artisan command [{$command}].";
        }

        if ($type === 'job' && is_string($job = ScheduledTask::scheduledJob($event)['job'] ?? null) && ! class_exists($job)) {
            $problems[] = "Task [{$name}] dispatches an unknown job class [{$job}].";
        }

        if ($type === 'closure' && ! $this->isCallable(ScheduledTask::callback($event))) {
            $problems[] = "Task [{$name}] calls an unknown callback.";
        }

        return $problems;
    }

    /**
     * Determine if the given timezone is valid.
     *
     * @param  string  $timezone
     * @return bool
     */
    protected function isValidTimezone($timezone)
    {
        try {
            new DateTimeZone($timezone);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Get the name of the Artisan command the given task runs.
     *
     * @param  \Illuminate\Console\Scheduling\Event  $event
     * @return string
     */
    protected function commandName(Event $event)
    {
        $command = Str::after(Event::normalizeCommand($event->command ?? ''), 'php artisan ');

        return trim(Str::before($command, ' '), '\'"');
    }

    /**
     * Determine if the given Artisan command exists.
     *
     * @param  string  $command
     * @return bool
     */
    protected function commandExists($command)
    {
        return array_key_exists($command, app(Kernel::class)->all());
    }

    /**
     * Determine if the given callback of a task can be called.
     *
     * @param  mixed  $callback
     * @return bool
     */
    protected function isCallable($callback)
    {
        if (is_string($callback) && Str::contains($callback, ['@', '::'])) {
            [$class, $method] = Str::contains($callback, '@') ? explode('@', $callback, 2) : explode('::', $callback, 2);

            return class_exists($class) && method_exists($class, $method);
        }

        if (is_string($callback)) {
            return function_exists($callback) || (class_exists($callback) && method_exists($callback, '__invoke'));
        }

        if (is_array($callback)) {
            return isset($callback[0], $callback[1]) && (is_object($callback[0]) || class_exists($callback[0]))
                && method_exists($callback[0], $callback[1]);
        }

        return is_callable($callback);
    }
}
