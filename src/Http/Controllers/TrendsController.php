<?php

namespace Laravel\Horizon\Http\Controllers;

use Laravel\Horizon\Contracts\TrendRepository;

class TrendsController extends Controller
{
    /**
     * Get the workload, wait and failure trends of every queue.
     *
     * @param  \Laravel\Horizon\Contracts\TrendRepository  $trends
     * @return array
     */
    public function index(TrendRepository $trends)
    {
        return $trends->get();
    }
}
