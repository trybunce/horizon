<?php

namespace Laravel\Horizon\Contracts;

interface PayloadSizeRepository
{
    /**
     * Get the sizes of the payloads pushed over the trends window, per job class and per queue.
     *
     * @return array{jobs: array<int, array>, queues: array<int, array>}
     */
    public function sizes();
}
