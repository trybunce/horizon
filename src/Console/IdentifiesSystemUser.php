<?php

namespace Laravel\Horizon\Console;

trait IdentifiesSystemUser
{
    /**
     * Get the name of the system user running the command, when known.
     *
     * @return string|null
     */
    protected function systemUser()
    {
        if (! function_exists('posix_geteuid') || ! $user = posix_getpwuid(posix_geteuid())) {
            return null;
        }

        return $user['name'] ?? null;
    }
}
