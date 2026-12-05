<?php

namespace Laravel\Horizon;

use Illuminate\Support\Lottery;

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
     * Get the share of pushed payloads whose size is recorded, from 0 to 1.
     *
     * @return float
     */
    public static function sampleRate()
    {
        $rate = config('horizon.payloads.sample_rate', 1.0);

        return is_numeric($rate) ? min(1.0, max(0.0, (float) $rate)) : 1.0;
    }

    /**
     * Determine if the size of the payload being pushed should be recorded.
     *
     * Below a sample rate of 1, each payload is recorded by chance.
     *
     * @return bool
     */
    public static function shouldRecord()
    {
        if (! static::enabled() || ($rate = static::sampleRate()) <= 0.0) {
            return false;
        }

        return $rate >= 1.0 || Lottery::odds($rate)->choose();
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
     * Get the given size in bytes as text, such as "312.5 KB".
     *
     * @param  int  $bytes
     * @return string
     */
    public static function readable($bytes)
    {
        foreach (['MB' => 1048576, 'KB' => 1024] as $unit => $size) {
            if ($bytes >= $size) {
                return round($bytes / $size, 1).' '.$unit;
            }
        }

        return $bytes.' B';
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
