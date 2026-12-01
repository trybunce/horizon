<?php

namespace Laravel\Horizon\Alerts;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class AlertEvents
{
    /**
     * The number of seconds events are kept.
     *
     * @var int
     */
    const RETENTION = 86400;

    /**
     * The Redis connection instance.
     *
     * @var \Illuminate\Contracts\Redis\Factory
     */
    public $redis;

    /**
     * Create a new alert events instance.
     *
     * @param  \Illuminate\Contracts\Redis\Factory  $redis
     * @return void
     */
    public function __construct(RedisFactory $redis)
    {
        $this->redis = $redis;
    }

    /**
     * Record an event a check reads later, such as a supervisor running out of memory.
     *
     * Events are only recorded while alerts and the check reading them are enabled.
     *
     * @param  string  $check
     * @param  array  $event
     * @return void
     */
    public function record($check, array $event)
    {
        if (! AlertManager::enabled() || ! config("horizon.alerts.checks.{$check}.enabled", true)) {
            return;
        }

        $now = Carbon::now()->getTimestamp();

        $key = 'alerts:events:'.$check;

        $this->connection()->zadd($key, $now, json_encode($event + ['at' => $now, 'id' => Str::random(12)]));
        $this->connection()->zremrangebyscore($key, '-inf', '('.($now - static::RETENTION));
        $this->connection()->expire($key, static::RETENTION);
    }

    /**
     * Get the events recorded for a check over the given number of seconds, oldest first.
     *
     * @param  string  $check
     * @param  int  $seconds
     * @return array<int, array>
     */
    public function since($check, $seconds)
    {
        $now = Carbon::now()->getTimestamp();

        return collect($this->connection()->zrangebyscore('alerts:events:'.$check, $now - $seconds, '+inf') ?: [])
            ->map(fn ($event) => json_decode($event, true))
            ->filter(fn ($event) => is_array($event))
            ->values()
            ->all();
    }

    /**
     * Get the Redis connection instance.
     *
     * @return \Illuminate\Redis\Connections\Connection
     */
    protected function connection()
    {
        return $this->redis->connection('horizon');
    }
}
