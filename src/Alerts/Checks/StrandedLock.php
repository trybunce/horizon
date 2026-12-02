<?php

namespace Laravel\Horizon\Alerts\Checks;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Repositories\UsesClusterAwarePipeline;

class StrandedLock extends Check
{
    use UsesClusterAwarePipeline;

    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'stranded_lock';
    }

    /**
     * Get the severity of the check's alerts when the configuration does not set one.
     *
     * @return string
     */
    public function defaultSeverity()
    {
        return 'critical';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['threshold' => 300];
    }

    /**
     * Get why the check can not run, if it can not.
     *
     * @return string|null
     */
    public function unavailable()
    {
        return config('horizon.lock_insights', true)
            ? null
            : 'Lock insights are off (horizon.lock_insights), so the locks jobs hold are not tracked.';
    }

    /**
     * Fire once per job class for unique or overlap locks still held "threshold" seconds after their job ended.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $threshold = (int) $this->setting('threshold', 300);
        $now = $this->now();

        $locks = collect(app(LockIndex::class)->inspect())
            ->filter(fn ($lock) => in_array($lock['state'], ['stranded', 'job_missing'], true));

        $ends = $this->jobEnds($locks->pluck('job_id')->filter(fn ($id) => is_string($id))->unique()->values()->all());

        return $locks
            ->filter(fn ($lock) => $now - ($ends[$lock['job_id'] ?? ''] ?? (int) $lock['held_since']) >= $threshold)
            ->groupBy(fn ($lock) => (string) ($lock['job'] ?? 'unknown'))
            ->map(fn ($locks, $job) => $this->alert(
                $job, "Locks of {$job} outlived their jobs",
                "{$locks->count()} unique or overlap locks of [{$job}] are still held more than {$this->seconds($threshold)} after their jobs ended, so new dispatches are skipped or held back. Release them on the Locks & Limits screen.",
                ['job' => $job, 'locks' => $locks->count(), 'threshold' => $threshold],
                $this->dashboardUrl('locks')
            ))
            ->values()
            ->all();
    }

    /**
     * Get when each of the given jobs ended, or started running for a lock held until processing.
     *
     * @param  array<int, string>  $ids
     * @return array<string, int>
     */
    protected function jobEnds(array $ids)
    {
        if (empty($ids)) {
            return [];
        }

        $records = array_values($this->pipeline(function ($pipe) use ($ids) {
            foreach ($ids as $id) {
                $pipe->hmget($id, ['status', 'completed_at', 'failed_at', 'reserved_at', 'updated_at']);
            }
        }));

        $ends = [];

        foreach ($ids as $index => $id) {
            [$status, $completed, $failed, $reserved, $updated] = array_pad(array_values((array) ($records[$index] ?? [])), 5, null);

            $end = match (true) {
                is_numeric($completed) => $completed,
                is_numeric($failed) => $failed,
                $status === 'reserved' && is_numeric($reserved) => $reserved,
                default => $updated,
            };

            if (is_numeric($end)) {
                $ends[$id] = (int) $end;
            }
        }

        return $ends;
    }

    /**
     * Get the Redis connection instance.
     *
     * @return \Illuminate\Redis\Connections\Connection
     */
    protected function connection()
    {
        return app(RedisFactory::class)->connection('horizon');
    }
}
