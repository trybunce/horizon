<?php

namespace Laravel\Horizon;

class MemoryLimit
{
    /**
     * The number of bytes in each unit.
     *
     * @var array<string, int>
     */
    protected static $units = [
        'K' => 1024,
        'M' => 1024 * 1024,
        'G' => 1024 * 1024 * 1024,
    ];

    /**
     * Get the given memory limit in bytes.
     *
     * A plain number is in megabytes, as everywhere in Horizon, while "512K", "512M" and "1G"
     * carry their unit. A percentage is of PHP's memory limit, as the queue worker reads it.
     *
     * @param  mixed  $limit
     * @return int|null
     */
    public static function toBytes($limit)
    {
        if (is_numeric($limit)) {
            return (int) round((float) $limit * static::$units['M']);
        }

        if (! is_string($limit) || ($limit = trim($limit)) === '') {
            return null;
        }

        if (str_ends_with($limit, '%')) {
            return static::percentageOfPhpLimit(substr($limit, 0, -1));
        }

        if (! preg_match('/^(\d+(?:\.\d+)?)\s*([KMG])B?$/i', $limit, $matches)) {
            return null;
        }

        return (int) round((float) $matches[1] * static::$units[strtoupper($matches[2])]);
    }

    /**
     * Get the given memory limit in megabytes.
     *
     * @param  mixed  $limit
     * @return float|null
     */
    public static function toMegabytes($limit)
    {
        $bytes = static::toBytes($limit);

        return is_null($bytes) ? null : $bytes / static::$units['M'];
    }

    /**
     * Get the given memory limit as the queue worker reads its memory option.
     *
     * The worker casts the option to whole megabytes, so a limit with a unit is converted,
     * rounded up so that a small limit does not become no limit at all.
     *
     * @param  mixed  $limit
     * @return mixed
     */
    public static function forWorker($limit)
    {
        if (is_numeric($limit) || ! is_string($limit) || str_ends_with(trim($limit), '%')) {
            return $limit;
        }

        $megabytes = static::toMegabytes($limit);

        return is_null($megabytes) ? $limit : max((int) ceil($megabytes), 1);
    }

    /**
     * Get the given percentage of PHP's memory limit in bytes.
     *
     * @param  string  $percentage
     * @return int|null
     */
    protected static function percentageOfPhpLimit($percentage)
    {
        $php = ini_parse_quantity((string) ini_get('memory_limit'));

        if (! is_numeric($percentage) || $php <= 0) {
            return null;
        }

        return (int) round($php * (float) $percentage / 100);
    }
}
