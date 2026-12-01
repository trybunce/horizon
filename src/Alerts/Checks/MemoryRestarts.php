<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\RecordsPushedQueues;
use Laravel\Horizon\RestartReasons;

class MemoryRestarts extends CountsRestarts
{
    /**
     * The number of job classes named in an alert.
     *
     * @var int
     */
    const JOBS_NAMED = 3;

    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'memory_restarts';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['threshold' => 10, 'window' => 900];
    }

    /**
     * Get the restart reason the check counts.
     *
     * @return string
     */
    protected function reason()
    {
        return RestartReasons::MEMORY;
    }

    /**
     * Fire for each supervisor whose workers ran out of memory too often over the window.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $window = (int) $this->setting('window', 900);
        $threshold = max(1, (int) $this->setting('threshold', 10));

        $supervisors = collect($this->fleet()->supervisors())->keyBy('name');

        return collect($this->restarts($window))
            ->filter(fn ($restarts) => $restarts >= $threshold)
            ->map(function ($restarts, $supervisor) use ($window, $supervisors) {
                $jobs = $this->hungriestJobs(array_keys((array) ($supervisors[$supervisor]->processes ?? [])));

                return $this->alert(
                    $supervisor, "Workers of {$supervisor} keep running out of memory",
                    "{$restarts} workers of supervisor [{$supervisor}] passed their memory limit and were restarted in the last {$this->seconds($window)}."
                        .(empty($jobs) ? '' : ' The jobs on its queues whose runs grow the heap the most: '.collect($jobs)->map(fn ($growth, $job) => "{$job} ({$growth} MB per job)")->implode(', ').'.'),
                    ['supervisor' => $supervisor, 'restarts' => $restarts, 'window' => $window, 'jobs' => array_keys($jobs)],
                    $this->dashboardUrl('metrics/insights')
                );
            })
            ->values()
            ->all();
    }

    /**
     * Get the job classes pushed to the given pools whose runs grow the heap the most, with megabytes per run.
     *
     * The jobs of a queue come from the queues the job repository recorded jobs being pushed to.
     *
     * @param  array<int, string>  $pools
     * @return array<string, float|int>
     */
    protected function hungriestJobs(array $pools)
    {
        $repository = app(JobRepository::class);
        $metrics = app(MetricsRepository::class);

        if (! $repository instanceof RecordsPushedQueues || ! method_exists($metrics, 'resourcesForJob') || ! method_exists($metrics, 'totalsForJob')) {
            return [];
        }

        $queues = collect($pools)->flatMap(function ($pool) {
            [$connection, $names] = array_pad(explode(':', $pool, 2), 2, '');

            return array_map(fn ($queue) => $connection.':'.$queue, explode(',', $names));
        })->all();

        return collect($repository->pushedQueues($this->now() - UnservedQueue::PUSHED_WITHIN))
            ->only($queues)
            ->flatten()
            ->unique()
            ->mapWithKeys(function ($job) use ($metrics) {
                $runs = $metrics->totalsForJob($job)['processed'];
                $growth = $metrics->resourcesForJob($job)['total_heap_growth'];

                return [$job => $runs > 0 ? $growth / $runs : 0];
            })
            ->filter(fn ($growth) => $growth > 0)
            ->sortDesc()
            ->take(static::JOBS_NAMED)
            ->map(function ($growth) {
                $megabytes = round($growth / 1048576, 1);

                return $megabytes == floor($megabytes) ? (int) $megabytes : $megabytes;
            })
            ->all();
    }
}
