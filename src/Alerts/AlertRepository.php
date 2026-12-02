<?php

namespace Laravel\Horizon\Alerts;

use Illuminate\Contracts\Redis\Factory as RedisFactory;

class AlertRepository
{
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
     * Get the state of every alert that is pending, held, sent or resolving, keyed by alert key.
     *
     * @return array<string, \Laravel\Horizon\Alerts\AlertState>
     */
    public function states()
    {
        $states = [];

        foreach ((array) $this->connection()->hgetall('alerts:states') as $key => $state) {
            if (is_array($state = json_decode($state, true))) {
                $states[$key] = AlertState::fromArray($state);
            }
        }

        ksort($states);

        return $states;
    }

    /**
     * Get the state of the given alert.
     *
     * @param  string  $key
     * @return \Laravel\Horizon\Alerts\AlertState|null
     */
    public function find($key)
    {
        $state = json_decode((string) $this->connection()->hget('alerts:states', $key), true);

        return is_array($state) ? AlertState::fromArray($state) : null;
    }

    /**
     * Store the state of an alert.
     *
     * @param  \Laravel\Horizon\Alerts\AlertState  $state
     * @return void
     */
    public function save(AlertState $state)
    {
        $this->connection()->hset('alerts:states', $state->alert->key, json_encode($state->toArray()));
    }

    /**
     * Forget the state of an alert.
     *
     * @param  string  $key
     * @return void
     */
    public function forget($key)
    {
        $this->connection()->hdel('alerts:states', $key);
    }

    /**
     * Record how a firing ended in the history, keeping the configured number of entries.
     *
     * @param  \Laravel\Horizon\Alerts\AlertState  $state
     * @param  string  $ended
     * @param  int  $now
     * @param  string|null  $by
     * @return void
     */
    public function recordHistory(AlertState $state, $ended, $now, $by = null)
    {
        $endedAt = $state->resolvedAt ?? (int) $now;

        $this->connection()->lpush('alerts:history', json_encode([
            'key' => $state->alert->key,
            'check' => $state->alert->check,
            'severity' => $state->alert->severity,
            'title' => $state->alert->title,
            'summary' => $state->alert->summary,
            'started_at' => $state->startedAt,
            'firing_at' => $state->firingAt,
            'ended_at' => $endedAt,
            'duration' => max(0, $endedAt - $state->startedAt),
            'ended' => $ended,
            'by' => $by,
            'notifications' => $state->notifications,
            'acknowledged_by' => $state->acknowledgedBy,
        ]));

        $this->connection()->ltrim('alerts:history', 0, max((int) config('horizon.alerts.history', 200), 1) - 1);
    }

    /**
     * Get the history of firings, newest first.
     *
     * @return array<int, array>
     */
    public function history()
    {
        return collect($this->connection()->lrange('alerts:history', 0, -1) ?: [])
            ->map(fn ($entry) => json_decode($entry, true))
            ->filter(fn ($entry) => is_array($entry))
            ->values()
            ->all();
    }

    /**
     * Store how the latest run of a check went.
     *
     * @param  string  $slug
     * @param  array  $status
     * @return void
     */
    public function saveCheckStatus($slug, array $status)
    {
        $this->connection()->hset('alerts:checks', $slug, json_encode($status));
    }

    /**
     * Get how the latest run of each check went, keyed by slug.
     *
     * @return array<string, array>
     */
    public function checkStatuses()
    {
        return collect((array) $this->connection()->hgetall('alerts:checks'))
            ->map(fn ($status) => json_decode($status, true))
            ->filter(fn ($status) => is_array($status))
            ->all();
    }

    /**
     * Get the quiet window that holds notifications back, if one is active at the given time.
     *
     * @param  int  $now
     * @return array{until: int, reason: string|null, by: string|null, started_at: int}|null
     */
    public function quietWindow($now)
    {
        $window = json_decode((string) $this->connection()->get('alerts:quiet'), true);

        return is_array($window) && ($window['until'] ?? 0) > $now ? $window : null;
    }

    /**
     * Start a quiet window until the given time, unless one already lasts longer.
     *
     * @param  int  $now
     * @param  int  $until
     * @param  string|null  $reason
     * @param  string|null  $by
     * @param  bool  $extendOnly
     * @return void
     */
    public function startQuietWindow($now, $until, $reason = null, $by = null, $extendOnly = false)
    {
        if ($extendOnly && ($current = $this->quietWindow($now)) && $current['until'] >= $until) {
            return;
        }

        $this->connection()->setex('alerts:quiet', max(1, $until - $now), json_encode([
            'until' => (int) $until,
            'reason' => $reason,
            'by' => $by,
            'started_at' => (int) $now,
        ]));
    }

    /**
     * End the quiet window now.
     *
     * @return void
     */
    public function endQuietWindow()
    {
        $this->connection()->del('alerts:quiet');
    }

    /**
     * Get the snoozes that are active at the given time, keyed by alert key or "check:{slug}".
     *
     * @param  int  $now
     * @return array<string, array{until: int, by: string|null}>
     */
    public function snoozes($now)
    {
        $snoozes = [];

        foreach ((array) $this->connection()->hgetall('alerts:snoozes') as $target => $snooze) {
            $snooze = json_decode($snooze, true);

            if (is_array($snooze) && ($snooze['until'] ?? 0) > $now) {
                $snoozes[$target] = $snooze;
            } else {
                $this->connection()->hdel('alerts:snoozes', $target);
            }
        }

        return $snoozes;
    }

    /**
     * Snooze an alert or every alert of a check ("check:{slug}") until the given time.
     *
     * @param  string  $target
     * @param  int  $until
     * @param  string|null  $by
     * @return void
     */
    public function snooze($target, $until, $by = null)
    {
        $this->connection()->hset('alerts:snoozes', $target, json_encode(['until' => (int) $until, 'by' => $by]));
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
