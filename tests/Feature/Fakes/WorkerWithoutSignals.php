<?php

namespace Laravel\Horizon\Tests\Feature\Fakes;

use Laravel\Horizon\Worker;

class WorkerWithoutSignals extends Worker
{
    /**
     * Determine if "async" signals are supported.
     *
     * @return bool
     */
    protected function supportsAsyncSignals()
    {
        // The daemon loop must not replace the signal handlers of the process that runs the tests...
        return false;
    }
}
