<?php

namespace Laravel\Horizon;

class JobResourceMeter
{
    /**
     * Indicates if the jobs should be measured.
     *
     * @var bool
     */
    public $enabled;

    /**
     * Indicates if the first job of the worker should be skipped.
     *
     * @var bool
     */
    public $skipFirstJob;

    /**
     * The number of jobs started by this worker.
     *
     * @var int
     */
    public $jobs = 0;

    /**
     * The job being measured and its memory and CPU time when it started.
     *
     * @var array{id: string, memory: int, cpu: float}|null
     */
    protected $current;

    /**
     * Create a new job resource meter.
     *
     * The flag is read once, so a worker keeps measuring or not until it restarts.
     *
     * @return void
     */
    public function __construct()
    {
        $this->enabled = (bool) config('horizon.insights.enabled', false);
        $this->skipFirstJob = (bool) config('horizon.insights.skip_first_job', true);
    }

    /**
     * Start measuring the given job.
     *
     * @param  string  $id
     * @return void
     */
    public function start($id)
    {
        $this->current = null;

        if (! $this->enabled || (++$this->jobs === 1 && $this->skipFirstJob)) {
            return;
        }

        memory_reset_peak_usage();

        $this->current = ['id' => $id, 'memory' => memory_get_usage(), 'cpu' => $this->cpuTime()];
    }

    /**
     * Stop measuring the given job and get its figures.
     *
     * The peak is the peak memory of the whole worker while it ran the job, so it can be
     * compared with the worker's memory limit. CPU time is in milliseconds.
     *
     * @param  string  $id
     * @return array{peak_memory: int, heap_growth: int, cpu: float}|null
     */
    public function stop($id)
    {
        if (($this->current['id'] ?? null) !== $id) {
            return null;
        }

        [$memory, $cpu] = [$this->current['memory'], $this->current['cpu']];

        $this->current = null;

        return [
            'peak_memory' => memory_get_peak_usage(),
            'heap_growth' => memory_get_usage() - $memory,
            'cpu' => round(max($this->cpuTime() - $cpu, 0) * 1000, 3),
        ];
    }

    /**
     * Get the user and system CPU time used by this process in seconds.
     *
     * @return float
     */
    protected function cpuTime()
    {
        $usage = getrusage();

        return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
            + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
    }
}
