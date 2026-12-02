<?php

namespace Laravel\Horizon\Tests\Feature\Concerns;

trait InteractsWithUniqueLocks
{
    /**
     * Skip the test when Horizon can not tell the owner of the unique lock a dispatch took.
     *
     * Laravel 11.39+ shares the lock key of a dispatch through the hidden context, which Horizon uses to find the owner.
     *
     * @return void
     */
    protected function requireUniqueLockOwners()
    {
        if (! trait_exists('Illuminate\Foundation\Queue\InteractsWithUniqueJobs')) {
            $this->markTestSkipped('Requires Laravel 11.39 or newer.');
        }
    }
}
