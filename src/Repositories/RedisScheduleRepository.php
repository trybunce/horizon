<?php

namespace Laravel\Horizon\Repositories;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\LuaScripts;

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
     * Delete a task and its history.
     *
     * @param  string  $id
     * @return void
     */
    public function forget($id)
    {
        $this->connection()->del('schedule:marks:'.$id);
        $this->connection()->hdel('schedule:tasks', $id);
        $this->connection()->hdel('schedule:checked', $id);
        $this->connection()->zrem('schedule:seen', $id);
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
