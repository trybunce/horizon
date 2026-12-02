<?php

namespace Laravel\Horizon\Listeners;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Alerts\AlertManager;

class RunAlertChecks
{
    /**
     * The number of seconds between two attempts of this process to run the checks.
     *
     * @var int
     */
    const ATTEMPT_EVERY = 5;

    /**
     * The alert manager instance.
     *
     * @var \Laravel\Horizon\Alerts\AlertManager
     */
    public $manager;

    /**
     * The time this process last tried to run the checks.
     *
     * @var int|null
     */
    protected $lastAttempt;

    /**
     * Create a new listener instance.
     *
     * @param  \Laravel\Horizon\Alerts\AlertManager  $manager
     * @return void
     */
    public function __construct(AlertManager $manager)
    {
        $this->manager = $manager;
    }

    /**
     * Run the alert checks when they are due, once per interval across every supervisor.
     *
     * @return void
     */
    public function handle()
    {
        if (! AlertManager::enabled()) {
            return;
        }

        $now = CarbonImmutable::now()->getTimestamp();

        if (! is_null($this->lastAttempt) && $now - $this->lastAttempt < static::ATTEMPT_EVERY) {
            return;
        }

        $this->lastAttempt = $now;

        $this->manager->runIfDue();
    }
}
