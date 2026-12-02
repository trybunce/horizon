<?php

namespace Laravel\Horizon\Http\Controllers;

use Laravel\Horizon\Contracts\InsightsRepository;

class InsightsController extends Controller
{
    /**
     * The insights repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\InsightsRepository
     */
    public $insights;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Contracts\InsightsRepository  $insights
     * @return void
     */
    public function __construct(InsightsRepository $insights)
    {
        parent::__construct();

        $this->insights = $insights;
    }

    /**
     * Get the number of worker restarts for each reason.
     *
     * @return array
     */
    public function restarts()
    {
        $this->ensureInsightsAreEnabled();

        return $this->insights->restarts();
    }

    /**
     * Get the number of worker restarts of each supervisor.
     *
     * @return array
     */
    public function restartsBySupervisor()
    {
        $this->ensureInsightsAreEnabled();

        return $this->insights->restartsBySupervisor();
    }

    /**
     * Get the average memory and cores used by the workers.
     *
     * @return array
     */
    public function workerResources()
    {
        $this->ensureInsightsAreEnabled();

        return $this->insights->workerResources();
    }

    /**
     * Get the memory peaks of the supervisors and masters and the workers per queue.
     *
     * @return array
     */
    public function supervisors()
    {
        $this->ensureInsightsAreEnabled();

        return $this->insights->supervisorInsights();
    }

    /**
     * Respond with a 404 unless insights are enabled.
     *
     * @return void
     */
    protected function ensureInsightsAreEnabled()
    {
        abort_unless(config('horizon.insights.enabled', false), 404);
    }
}
