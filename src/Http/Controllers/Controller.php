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
}
