<?php

namespace Laravel\Horizon;

class PayloadSizes
{
    /**
     * The size classes of the histogram, keyed by label with the largest size of each in bytes.
     *
     * The last class has no upper bound.
     *
     * @var array<string, int|null>
     */
    const CLASSES = [
        '≤ 1 KB' => 1024,
        '≤ 10 KB' => 10240,
        '≤ 100 KB' => 102400,
        '≤ 1 MB' => 1048576,
        '> 1 MB' => null,
    ];

    /**
     * Determine if the sizes of pushed payloads are recorded.
     *
     * @return bool
     */
    public static function enabled()
    {
        return (bool) config('horizon.payloads.enabled', true);
    }

    /**
     * Determine if the size of the payload being pushed should be recorded.
     *
     * @return bool
     */
    public static function shouldRecord()
    {
        return static::enabled();
    }

    /**
     * Get the size in bytes above which a payload is large, or zero when no payload is.
     *
     * @return int
     */
    public static function warnBytes()
    {
        return max(0, (int) config('horizon.payloads.warn_bytes', 262144));
    }

    /**
     * Determine if a payload of the given size in bytes is large.
     *
     * @param  int  $bytes
     * @return bool
     */
    public static function isLarge($bytes)
    {
        return ($limit = static::warnBytes()) > 0 && $bytes > $limit;
    }

    /**
     * Get the index of the histogram class the given size in bytes falls in.
     *
     * @param  int  $bytes
     * @return int
     */
    public static function sizeClass($bytes)
    {
        foreach (array_values(static::CLASSES) as $index => $limit) {
            if (is_null($limit) || $bytes <= $limit) {
                return $index;
            }
        }

        return count(static::CLASSES) - 1;
    }
}
