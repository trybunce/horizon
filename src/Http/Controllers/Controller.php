<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Laravel\Horizon\Http\Middleware\Authenticate;

class Controller extends BaseController
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware(Authenticate::class);
    }

    /**
     * Decode the given raw job payload for the dashboard, without the job's unique lock details.
     *
     * The unique lock owner can release the lock, and its key and unique ID often hold personal data.
     *
     * @param  string|null  $payload
     * @return mixed
     */
    protected function decodePayload($payload)
    {
        $decoded = json_decode((string) $payload);

        if (! is_object($decoded)) {
            return $decoded;
        }

        unset($decoded->uniqueLock);

        if (isset($decoded->{'illuminate:log:context'}->hidden) && is_object($decoded->{'illuminate:log:context'}->hidden)) {
            unset(
                $decoded->{'illuminate:log:context'}->hidden->laravel_unique_job_key,
                $decoded->{'illuminate:log:context'}->hidden->laravel_unique_job_lock_owner
            );
        }

        return $decoded;
    }

    /**
     * Get the validated job list filters from the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    protected function jobFilters(Request $request)
    {
        $filters = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'queue' => ['nullable', 'string', 'max:255'],
        ]);

        return array_filter($filters, fn ($value) => $value !== null && $value !== '');
    }

    /**
     * Get the validated, unique job IDs of a bulk action from the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    protected function jobIds(Request $request)
    {
        $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['required', 'string', 'max:255'],
        ]);

        return array_values(array_unique($request->input('ids')));
    }

    /**
     * Get the names of the queue connections that use the Redis driver.
     *
     * @return array
     */
    protected function redisConnections()
    {
        return collect(config('queue.connections', []))
            ->filter(fn ($config) => ($config['driver'] ?? null) === 'redis')
            ->keys()
            ->all();
    }
}
