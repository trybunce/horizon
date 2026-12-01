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
