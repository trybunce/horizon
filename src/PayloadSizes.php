<?php

namespace Laravel\Horizon;

class PayloadSizes
{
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
}
