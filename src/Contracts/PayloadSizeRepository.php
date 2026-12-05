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

    /**
     * Get the large payloads pushed since the given time, newest first.
     *
     * @param  int  $since
     * @param  int|null  $limit
     * @return array<int, array{id: string|null, job: string, connection: string, queue: string, bytes: int, at: int}>
     */
    public function largePayloads($since, $limit = null);
}
