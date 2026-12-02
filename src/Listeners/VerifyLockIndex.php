<?php

namespace Laravel\Horizon\Listeners;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Locks\LockIndex;
use Throwable;

class VerifyLockIndex
{
    /**
     * The last time a batch of locks was verified.
     *
     * @var \Carbon\CarbonImmutable
     */
    public $lastVerified;

    /**
     * The position in the index of the next batch.
     *
     * @var int
     */
    public $offset = 0;

    /**
     * The number of locks verified in each batch.
     *
     * @var int
     */
    public $batch = 100;

    /**
     * How many minutes to wait in between each batch.
     *
     * @var int
     */
    public $frequency = 1;

    /**
     * Handle the event.
     *
     * @param  \Laravel\Horizon\Events\MasterSupervisorLooped  $event
     * @return void
     */
    public function handle(MasterSupervisorLooped $event)
    {
        if (isset($this->lastVerified) && $this->lastVerified->gt(CarbonImmutable::now()->subMinutes($this->frequency))) {
            return;
        }

        $this->lastVerified = CarbonImmutable::now();

        try {
            $this->offset = app(LockIndex::class)->verify($this->offset, $this->batch);
        } catch (Throwable) {
            $this->offset = 0;
        }
    }
}
