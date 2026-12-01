<?php

namespace Laravel\Horizon\Contracts;

interface RecordsPushedQueues
{
    /**
     * Get the queues jobs were pushed to since the given time, keyed by "connection:queue", with the job classes pushed.
     *
     * A job repository records the queue in the same Redis call that stores a pushed job, while
     * Laravel\Horizon\Alerts\AlertManager::recordsPushedQueues() says so.
     *
     * @param  int  $since
     * @return array<string, array<int, string>>
     */
    public function pushedQueues($since);
}
