<?php

namespace Laravel\Horizon\Tests\Feature\Alerts\Fakes;

use Laravel\Horizon\Alerts\Checks\Check;

class FakeCheck extends Check
{
    /**
     * The subjects the check reports an alert for.
     *
     * @var array<int, string>
     */
    public static $subjects = [];

    /**
     * The exception the check throws, if any.
     *
     * @var \Throwable|null
     */
    public static $exception;

    /**
     * The number of times the check ran.
     *
     * @var int
     */
    public static $runs = 0;

    /**
     * Reset the fake.
     *
     * @return void
     */
    public static function reset()
    {
        static::$subjects = [];
        static::$exception = null;
        static::$runs = 0;
    }

    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'fake';
    }

    /**
     * Run the check.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        static::$runs++;

        if (static::$exception) {
            throw static::$exception;
        }

        return array_map(
            fn ($subject) => $this->alert($subject, "Fake {$subject}", "The fake check reports {$subject}.", ['subject' => $subject]),
            static::$subjects
        );
    }
}
