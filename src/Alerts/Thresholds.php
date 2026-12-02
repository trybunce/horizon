<?php

namespace Laravel\Horizon\Alerts;

class Thresholds
{
    /**
     * Resolve the threshold of a queue, or of the queues of a pool, from the overrides of a check.
     *
     * Overrides are keyed by queue or pool, with or without the connection, like "redis:emails"
     * or "high,default". An entry for the queue beats an entry for its pool, and pool entries
     * beat the fallbacks, such as "horizon.waits". Among several entries of the same kind the
     * lowest one that is not turned off wins. Only an integer 0 turns an entry off, so the
     * string "0" from env() is a threshold of 0. Non-numeric entries are ignored. Without
     * any entry the default applies. Returns null when the entries turn the check off.
     *
     * @param  array  $overrides
     * @param  string  $connection
     * @param  array<int, string>  $queues
     * @param  array<int, string>  $pools
     * @param  int|float|null  $default
     * @param  array<int, mixed>  $fallbacks
     * @return int|float|null
     */
    public static function forQueues(array $overrides, $connection, array $queues, array $pools, $default, array $fallbacks = [])
    {
        $fallbacks = array_values(array_filter($fallbacks, 'is_numeric'));

        foreach ([static::entries($overrides, $connection, $queues), static::entries($overrides, $connection, $pools), $fallbacks] as $candidates) {
            if (! empty($candidates)) {
                return static::lowest($candidates);
            }
        }

        return $default;
    }

    /**
     * Resolve the threshold of the given name, such as a job class, from overrides keyed by that name.
     *
     * @param  array  $overrides
     * @param  array<int, string>  $names
     * @param  int|float|null  $default
     * @return int|float|null
     */
    public static function forNames(array $overrides, array $names, $default)
    {
        $candidates = collect($names)
            ->filter(fn ($name) => array_key_exists($name, $overrides) && is_numeric($overrides[$name]))
            ->map(fn ($name) => $overrides[$name])
            ->values()
            ->all();

        return empty($candidates) ? $default : static::lowest($candidates);
    }

    /**
     * Get the numeric override entries of the given queues or pools, with or without the connection.
     *
     * @param  array  $overrides
     * @param  string  $connection
     * @param  array<int, string>  $names
     * @return array<int, int|float|string>
     */
    public static function entries(array $overrides, $connection, array $names)
    {
        $entries = [];

        foreach ($names as $name) {
            foreach (array_unique([$connection.':'.$name, $name]) as $key) {
                if (array_key_exists($key, $overrides) && is_numeric($overrides[$key])) {
                    $entries[] = $overrides[$key];
                }
            }
        }

        return $entries;
    }

    /**
     * Get the lowest of the given thresholds that is not turned off, or null when all of them are.
     *
     * @param  array<int, int|float|string>  $values
     * @return int|float|null
     */
    public static function lowest(array $values)
    {
        $values = array_filter($values, fn ($value) => $value !== 0);

        return empty($values) ? null : min(array_map(fn ($value) => $value + 0, $values));
    }
}
