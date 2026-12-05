<?php

namespace Laravel\Horizon\RedisInsight;

use Throwable;

class Failure
{
    /**
     * Describe why the given Redis command failed, without the exception's message.
     *
     * An error of the server itself is named by its code, such as ERR or NOPERM. Any other error,
     * such as a lost connection, is named by its class, as its message may hold the host.
     *
     * @param  string  $command
     * @param  \Throwable  $e
     * @return string
     */
    public static function describe($command, Throwable $e)
    {
        $reason = preg_match('/^-?([A-Z]{2,}[A-Z_]*)(\s|$)/', $e->getMessage(), $matches)
            ? $matches[1]
            : class_basename($e);

        return "{$command} failed ({$reason})";
    }
}
