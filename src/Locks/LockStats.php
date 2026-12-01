<?php

namespace Laravel\Horizon\Locks;

use Illuminate\Support\Carbon;

class LockStats extends InsightRepository
{
    /**
     * The number of seconds counted in each bucket.
     *
     * @var int
     */
    const BUCKET_SECONDS = 600;

    /**
     * The number of seconds a bucket is kept.
     *
     * @var int
     */
    const BUCKET_TTL = 90000;

    /**
     * The number of recently skipped dispatches kept.
     *
     * @var int
     */
    const RECENT_SKIPS = 50;

    /**
     * Record a dispatch that was skipped because its unique lock was held.
     *
     * @param  string  $job
     * @param  string|null  $uniqueId
     * @param  string|null  $key
     * @return void
     */
    public function recordSkipped($job, $uniqueId, $key)
    {
        $this->increment(["skipped|{$job}" => 1], function ($pipe) use ($job, $uniqueId, $key) {
            $pipe->lpush('lock_skipped_recent', json_encode([
                'job' => $job,
                'unique_id' => $uniqueId,
                'key' => $key,
                'at' => Carbon::now()->getTimestamp(),
            ]));

            $pipe->ltrim('lock_skipped_recent', 0, static::RECENT_SKIPS - 1);
        });
    }

    /**
     * Get the recently skipped dispatches, newest first.
     *
     * @return array
     */
    public function recentSkipped()
    {
        if (! $this->enabled()) {
            return [];
        }

        return collect($this->connection()->lrange('lock_skipped_recent', 0, static::RECENT_SKIPS - 1) ?: [])
            ->map(fn ($skip) => json_decode($skip, true))
            ->filter(fn ($skip) => is_array($skip))
            ->values()
            ->all();
    }

    /**
     * Add the given amounts to the counters of the current bucket.
     *
     * @param  array<string, int>  $counters
     * @param  callable|null  $callback
     * @return void
     */
    public function increment(array $counters, ?callable $callback = null)
    {
        $key = 'lock_stats:'.$this->bucket(Carbon::now()->getTimestamp());

        $this->write(function () use ($key, $counters, $callback) {
            $this->pipeline(function ($pipe) use ($key, $counters, $callback) {
                foreach ($counters as $field => $amount) {
                    $pipe->hincrby($key, $field, $amount);
                }

                $pipe->expire($key, static::BUCKET_TTL);

                if ($callback) {
                    $callback($pipe);
                }
            });
        });
    }

    /**
     * Get the counters summed over the given number of seconds, keyed by field.
     *
     * @param  int  $seconds
     * @return array<string, int>
     */
    public function totals($seconds = 86400)
    {
        if (! $this->enabled()) {
            return [];
        }

        $now = Carbon::now()->getTimestamp();

        $keys = [];

        for ($bucket = $this->bucket($now - $seconds + 1); $bucket <= $now; $bucket += static::BUCKET_SECONDS) {
            $keys[] = 'lock_stats:'.$bucket;
        }

        $buckets = $this->pipeline(function ($pipe) use ($keys) {
            foreach ($keys as $key) {
                $pipe->hgetall($key);
            }
        });

        $totals = [];

        foreach ($buckets as $counters) {
            foreach (is_array($counters) ? $counters : [] as $field => $count) {
                $totals[$field] = ($totals[$field] ?? 0) + (int) $count;
            }
        }

        return $totals;
    }

    /**
     * Get the start of the bucket the given time falls in.
     *
     * @param  int  $time
     * @return int
     */
    protected function bucket($time)
    {
        return intdiv($time, static::BUCKET_SECONDS) * static::BUCKET_SECONDS;
    }
}
