<?php

namespace Laravel\Horizon\Exceptions;

use RuntimeException;

class InvalidSchedule extends RuntimeException
{
    /**
     * The problems found in the schedule.
     *
     * @var array<int, string>
     */
    public $problems = [];

    /**
     * Create a new exception instance for the given problems.
     *
     * @param  array<int, string>  $problems
     * @return static
     */
    public static function withProblems(array $problems)
    {
        return tap(new static(static::describe($problems)), fn ($exception) => $exception->problems = $problems);
    }

    /**
     * Describe the given problems.
     *
     * @param  array<int, string>  $problems
     * @return string
     */
    public static function describe(array $problems)
    {
        return "The schedule is invalid:\n- ".implode("\n- ", $problems);
    }
}
