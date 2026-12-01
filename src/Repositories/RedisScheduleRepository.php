<?php

namespace Laravel\Horizon\Repositories;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\LuaScripts;
use Throwable;

class RedisScheduleRepository implements ScheduleRepository
{
    /**
     * The number of cron slots kept per task.
     *
     * @var int
     */
    public const SLOTS = 30;

    /**
     * The seconds after which a task, host or tick no scheduler reported is forgotten.
     *
     * @var int
     */
    public const FORGET_AFTER = 3600;

    /**
     * The seconds after which a run that never finished is marked as having no end.
     *
     * @var int
     */
    public const NO_END_AFTER = 86400;

    /**
     * The seconds without a tick after which the scheduler is considered stalled.
     *
     * @var int
     */
    public const STALLED_AFTER = 120;

    /**
     * The Redis connection instance.
     *
     * @var \Illuminate\Contracts\Redis\Factory
     */
    public $redis;

    /**
     * Create a new repository instance.
     *
     * @param  \Illuminate\Contracts\Redis\Factory  $redis
     * @return void
     */
    public function __construct(RedisFactory $redis)
    {
        $this->redis = $redis;
    }

    /**
     * Record that a scheduler on the given host started working through a minute.
     *
     * @param  string  $host
     * @param  string  $environment
     * @param  int  $minute
     * @return string
     */
    public function startTick($host, $environment, $minute)
    {
        $now = CarbonImmutable::now()->getTimestamp();

        $this->forgetStale('schedule:hosts', 'last_tick', $now);
        $this->forgetStale('schedule:ticks', 'started_at', $now);

        $this->connection()->hset('schedule:hosts', $host, json_encode([
            'host' => $host, 'environment' => $environment, 'last_tick' => $now,
        ]));

        $this->connection()->hset('schedule:ticks', $tick = $host.':'.getmypid(), json_encode([
            'host' => $host, 'minute' => (int) $minute, 'started_at' => $now,
        ]));

        return $tick;
    }

    /**
     * Record that a scheduler finished working through its minute.
     *
     * @param  string  $tick
     * @return void
     */
    public function finishTick($tick)
    {
        $this->connection()->hdel('schedule:ticks', $tick);
    }

    /**
     * Register the tasks a scheduler considers on a tick and drop the tasks no scheduler reports anymore.
     *
     * @param  array  $tasks
     * @param  string  $host
     * @param  int  $minute
     * @return void
     */
    public function register(array $tasks, $host, $minute)
    {
        if (empty($tasks)) {
            return;
        }

        $now = CarbonImmutable::now()->getTimestamp();

        $definitions = [];

        foreach ($tasks as $task) {
            $definitions[] = $task['id'];
            $definitions[] = json_encode($task + ['host' => $host, 'last_seen' => $now]);
        }

        $this->connection()->eval(
            LuaScripts::registerScheduledTasks(), 3, 'schedule:tasks', 'schedule:seen', 'schedule:checked',
            $now, (int) $minute - 60, ...$definitions
        );

        foreach ((array) $this->connection()->zrangebyscore('schedule:seen', '-inf', '('.($now - static::FORGET_AFTER)) as $id) {
            $this->forget($id);
        }
    }

    /**
     * Merge a report into the mark of a task for the given minute.
     *
     * @param  string  $id
     * @param  int  $minute
     * @param  array  $report
     * @param  int  $runs
     * @return void
     */
    public function record($id, $minute, array $report, $runs = 0)
    {
        $this->connection()->eval(
            LuaScripts::recordScheduleMark(), 1, 'schedule:marks:'.$id,
            (int) $minute, json_encode(array_filter($report, fn ($value) => ! is_null($value))), (int) $runs, static::SLOTS
        );
    }

    /**
     * Get the minute and mark of the newest run of a task still running on the given host.
     *
     * @param  string  $id
     * @param  string  $host
     * @return array|null
     */
    public function running($id, $host)
    {
        foreach (array_reverse($this->storedMarks($id), true) as $minute => $mark) {
            if (($mark['status'] ?? null) === 'running' && ($mark['host'] ?? null) === $host) {
                return [$minute, $mark];
            }
        }

        return null;
    }

    /**
     * Get all of the registered tasks.
     *
     * @return array
     */
    public function tasks()
    {
        return collect($this->connection()->hgetall('schedule:tasks') ?: [])
            ->map(fn ($task) => json_decode($task, true))
            ->filter()
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * Get a registered task.
     *
     * @param  string  $id
     * @return array|null
     */
    public function task($id)
    {
        $task = $this->connection()->hget('schedule:tasks', $id);

        return $task ? json_decode($task, true) : null;
    }

    /**
     * Get the marks of a task, keyed and ordered by minute.
     *
     * A run that started more than a day ago and never finished has no end.
     *
     * @param  string  $id
     * @return array
     */
    public function marks($id)
    {
        $marks = $this->storedMarks($id);

        $threshold = CarbonImmutable::now()->getTimestamp() - static::NO_END_AFTER;

        foreach ($marks as $minute => $mark) {
            if (($mark['status'] ?? null) === 'running' && ($mark['started_at'] ?? $minute) < $threshold) {
                $this->record($id, $minute, ['status' => 'no_end']);

                $marks[$minute]['status'] = 'no_end';
            }
        }

        return $marks;
    }

    /**
     * Get the hosts of the schedulers that reported recently.
     *
     * @return array
     */
    public function hosts()
    {
        $threshold = CarbonImmutable::now()->getTimestamp() - static::FORGET_AFTER;

        return collect($this->connection()->hgetall('schedule:hosts') ?: [])
            ->map(fn ($host) => json_decode($host, true))
            ->filter(fn ($host) => is_array($host) && ($host['last_tick'] ?? 0) >= $threshold)
            ->sortBy('host')
            ->values()
            ->all();
    }

    /**
     * Mark the due slots no scheduler ran or skipped as missed.
     *
     * A slot is missed once it is a minute old and no scheduler still works through its minute. Slots
     * of paused tasks, of tasks limited to environments no reporting scheduler runs, before a task was
     * first seen or after it left the schedule while schedulers kept reporting are never missed.
     *
     * @return void
     */
    public function detectMissed()
    {
        if (empty($tasks = $this->tasks())) {
            return;
        }

        $now = CarbonImmutable::now()->getTimestamp();

        $until = $this->minuteOf($now - 60);
        $latest = max(array_map(fn ($task) => $this->minuteOf($task['last_seen'] ?? 0), $tasks));
        $environments = array_column($this->hosts(), 'environment');
        $working = $this->workingMinutes($now);
        $paused = $this->paused();
        $checked = $this->connection()->hgetall('schedule:checked') ?: [];

        foreach ($tasks as $task) {
            $seen = $this->minuteOf($task['last_seen'] ?? 0);

            $from = (int) ($checked[$task['id']] ?? $seen - 60);
            $to = $seen >= $latest ? $until : min($until, $seen);

            if ($to <= $from) {
                continue;
            }

            $checkedUntil = $to;

            if (! in_array($task['id'], $paused, true) && $this->runsIn($task, $environments)) {
                $marks = $this->storedMarks($task['id']);

                foreach ($this->dueSlots($task, $from, $to) as $slot) {
                    if (in_array($slot, $working, true)) {
                        $checkedUntil = min($checkedUntil, $slot - 60);
                    } elseif (! isset($marks[$slot])) {
                        $this->record($task['id'], $slot, ['status' => 'missed']);
                    }
                }
            }

            $this->connection()->hset('schedule:checked', $task['id'], $checkedUntil);
        }
    }

    /**
     * Get the host and time of the last tick a scheduler started.
     *
     * @return array|null
     */
    public function lastTick()
    {
        $last = collect($this->connection()->hgetall('schedule:hosts') ?: [])
            ->map(fn ($host) => json_decode($host, true))
            ->filter()
            ->sortBy('last_tick')
            ->last();

        return $last ? ['host' => $last['host'], 'at' => (int) $last['last_tick']] : null;
    }

    /**
     * Determine if no scheduler started a tick for a couple of minutes.
     *
     * @return bool
     */
    public function stalled()
    {
        $tick = $this->lastTick();

        return is_null($tick) || $tick['at'] < CarbonImmutable::now()->getTimestamp() - static::STALLED_AFTER;
    }

    /**
     * Pause a task on every scheduler.
     *
     * @param  string  $id
     * @return void
     */
    public function pause($id)
    {
        $this->connection()->sadd('schedule:paused', $id);
    }

    /**
     * Resume a paused task.
     *
     * @param  string  $id
     * @return void
     */
    public function resume($id)
    {
        $this->connection()->srem('schedule:paused', $id);
    }

    /**
     * Get the IDs of the paused tasks.
     *
     * @return array
     */
    public function paused()
    {
        $paused = (array) $this->connection()->smembers('schedule:paused');

        sort($paused);

        return $paused;
    }

    /**
     * Determine if a task is paused.
     *
     * @param  string  $id
     * @return bool
     */
    public function isPaused($id)
    {
        return (bool) $this->connection()->sismember('schedule:paused', $id);
    }

    /**
     * Record that a run of a task was requested and queued.
     *
     * Requested runs are kept apart from the cron slots, so they never push a slot out.
     *
     * @param  string  $id
     * @param  string  $run
     * @param  string|null  $by
     * @return void
     */
    public function queueRun($id, $run, $by)
    {
        $this->updateRun($id, $run, [
            'run' => $run,
            'status' => 'queued',
            'by' => $by,
            'queued_at' => CarbonImmutable::now()->getTimestamp(),
        ]);

        $runs = $this->storedRuns($id);

        foreach (array_slice(array_keys($runs), 0, max(count($runs) - static::SLOTS, 0)) as $old) {
            $this->connection()->hdel('schedule:runs:'.$id, $old);
        }
    }

    /**
     * Update a requested run of a task.
     *
     * @param  string  $id
     * @param  string  $run
     * @param  array  $attributes
     * @return void
     */
    public function updateRun($id, $run, array $attributes)
    {
        $current = json_decode((string) $this->connection()->hget('schedule:runs:'.$id, $run), true) ?: ['run' => $run];

        $this->connection()->hset('schedule:runs:'.$id, $run, json_encode(
            array_filter(array_merge($current, $attributes), fn ($value) => ! is_null($value))
        ));
    }

    /**
     * Get the requested runs of a task, keyed by run ID and ordered by the time they were requested.
     *
     * A run that started more than a day ago and never finished has no end.
     *
     * @param  string  $id
     * @return array
     */
    public function runs($id)
    {
        $threshold = CarbonImmutable::now()->getTimestamp() - static::NO_END_AFTER;

        return array_map(function ($run) use ($id, $threshold) {
            if (($run['status'] ?? null) === 'running' && ($run['started_at'] ?? 0) < $threshold) {
                $this->updateRun($id, $run['run'], ['status' => 'no_end']);

                $run['status'] = 'no_end';
            }

            return $run;
        }, $this->storedRuns($id));
    }

    /**
     * Delete a task and its history.
     *
     * @param  string  $id
     * @return void
     */
    public function forget($id)
    {
        $this->connection()->del('schedule:marks:'.$id);
        $this->connection()->del('schedule:runs:'.$id);
        $this->connection()->hdel('schedule:tasks', $id);
        $this->connection()->hdel('schedule:checked', $id);
        $this->connection()->zrem('schedule:seen', $id);
        $this->connection()->srem('schedule:paused', $id);
    }

    /**
     * Get the stored marks of a task, keyed and ordered by minute.
     *
     * @param  string  $id
     * @return array
     */
    protected function storedMarks($id)
    {
        $marks = collect($this->connection()->hgetall('schedule:marks:'.$id) ?: [])
            ->map(fn ($mark) => json_decode($mark, true))
            ->filter()
            ->all();

        ksort($marks, SORT_NUMERIC);

        return $marks;
    }

    /**
     * Get the stored requested runs of a task, keyed by run ID and ordered by the time they were requested.
     *
     * @param  string  $id
     * @return array
     */
    protected function storedRuns($id)
    {
        return collect($this->connection()->hgetall('schedule:runs:'.$id) ?: [])
            ->map(fn ($run) => json_decode($run, true))
            ->filter(fn ($run) => is_array($run) && isset($run['run']))
            ->sortBy(fn ($run) => [$run['queued_at'] ?? 0, $run['run']])
            ->all();
    }

    /**
     * Get the due slots of a task after the first and up to the last given minute, oldest first.
     *
     * @param  array  $task
     * @param  int  $after
     * @param  int  $until
     * @return array
     */
    protected function dueSlots(array $task, $after, $until)
    {
        $slots = [];

        try {
            $cron = new CronExpression($task['expression']);

            $time = CarbonImmutable::createFromTimestamp($until);

            while (count($slots) < static::SLOTS) {
                $slot = $cron->getPreviousRunDate($time, 0, empty($slots), $task['timezone'])->getTimestamp();

                if ($slot <= $after) {
                    break;
                }

                $slots[] = $slot;

                $time = CarbonImmutable::createFromTimestamp($slot);
            }
        } catch (Throwable) {
            //
        }

        return array_reverse($slots);
    }

    /**
     * Determine if a task runs in any of the given environments.
     *
     * @param  array  $task
     * @param  array  $environments
     * @return bool
     */
    protected function runsIn(array $task, array $environments)
    {
        $limited = $task['flags']['environments'] ?? [];

        return empty($limited) || ! empty(array_intersect($limited, $environments));
    }

    /**
     * Get the minutes schedulers are still working through.
     *
     * @param  int  $now
     * @return array
     */
    protected function workingMinutes($now)
    {
        return collect($this->connection()->hgetall('schedule:ticks') ?: [])
            ->map(fn ($tick) => json_decode($tick, true))
            ->filter(fn ($tick) => is_array($tick) && ($tick['started_at'] ?? 0) >= $now - static::FORGET_AFTER)
            ->map(fn ($tick) => (int) $tick['minute'])
            ->values()
            ->all();
    }

    /**
     * Get the start of the minute of the given timestamp.
     *
     * @param  int  $timestamp
     * @return int
     */
    protected function minuteOf($timestamp)
    {
        return intdiv((int) $timestamp, 60) * 60;
    }

    /**
     * Forget the entries of a hash whose time is older than the retention.
     *
     * @param  string  $key
     * @param  string  $attribute
     * @param  int  $now
     * @return void
     */
    protected function forgetStale($key, $attribute, $now)
    {
        foreach ($this->connection()->hgetall($key) ?: [] as $field => $value) {
            if ((json_decode($value, true)[$attribute] ?? 0) < $now - static::FORGET_AFTER) {
                $this->connection()->hdel($key, $field);
            }
        }
    }

    /**
     * Get the Redis connection instance.
     *
     * @return \Illuminate\Redis\Connections\Connection
     */
    public function connection()
    {
        return $this->redis->connection('horizon');
    }
}
