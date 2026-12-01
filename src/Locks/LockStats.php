<?php

namespace Laravel\Horizon\Locks;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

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
     * @param  string|null  $lockHash
     * @return void
     */
    public function recordSkipped($job, $uniqueId, $lockHash)
    {
        $this->increment(["skipped|{$job}" => 1], function ($pipe) use ($job, $uniqueId, $lockHash) {
            $pipe->lpush('lock_skipped_recent', json_encode([
                'job' => $job,
                'unique_id' => $uniqueId,
                'lock_hash' => $lockHash,
                'at' => Carbon::now()->getTimestamp(),
            ]));

            $pipe->ltrim('lock_skipped_recent', 0, static::RECENT_SKIPS - 1);
        });
    }

    /**
     * Record the outcome of a rate limit, exception throttle, or overlap guard for a job.
     *
     * @param  string  $type
     * @param  string  $name
     * @param  string  $job
     * @param  string  $outcome
     * @param  array  $config
     * @param  \Throwable|null  $exception
     * @return void
     */
    public function recordLimit($type, $name, $job, $outcome, array $config = [], ?Throwable $exception = null)
    {
        $id = md5("{$type}|{$name}|{$job}");

        $this->increment(["limit|{$id}|{$outcome}" => 1], function ($pipe) use ($id, $type, $name, $job, $config, $exception) {
            $pipe->hset('lock_limits', $id, json_encode(compact('type', 'name', 'job', 'config')));
            $pipe->expire('lock_limits', static::BUCKET_TTL);

            if ($exception) {
                $pipe->hset('lock_limit_exceptions', $id, json_encode([
                    'class' => get_class($exception),
                    'message' => Str::limit($exception->getMessage(), 500),
                    'location' => $exception->getFile().':'.$exception->getLine(),
                    'at' => Carbon::now()->getTimestamp(),
                ]));

                $pipe->expire('lock_limit_exceptions', static::BUCKET_TTL);
            }
        });
    }

    /**
     * Record a debounced job that was queued, superseded, or forced to run by its maximum wait.
     *
     * @param  string  $job
     * @param  string  $outcome
     * @return void
     */
    public function recordDebounce($job, $outcome)
    {
        $this->increment(["debounce|{$job}|{$outcome}" => 1]);
    }

    /**
     * Get the rate limits, exception throttles, and overlap guards used in the last day, with their counts.
     *
     * @param  array|null  $totals
     * @return array
     */
    public function limits(?array $totals = null)
    {
        if (! $this->enabled()) {
            return [];
        }

        $counts = [];

        foreach ($totals ?? $this->totals() as $field => $count) {
            if (str_starts_with($field, 'limit|')) {
                [, $id, $outcome] = explode('|', $field, 3);

                $counts[$id][$outcome] = $count;
            }
        }

        if (empty($counts)) {
            return [];
        }

        $ids = array_keys($counts);

        $limits = $this->connection()->hmget('lock_limits', $ids);
        $exceptions = $this->connection()->hmget('lock_limit_exceptions', $ids);

        return collect($ids)->map(function ($id, $index) use ($counts, $limits, $exceptions) {
            $limit = json_decode($limits[$index] ?? '', true);

            return is_array($limit) ? array_merge($limit, [
                'released' => $counts[$id]['released'] ?? 0,
                'dropped' => $counts[$id]['dropped'] ?? 0,
                'exceptions' => $counts[$id]['exceptions'] ?? 0,
                'last_exception' => json_decode($exceptions[$index] ?? '', true),
            ]) : null;
        })->filter()->sortBy([['type', 'asc'], ['name', 'asc'], ['job', 'asc']])->values()->all();
    }

    /**
     * Get the debounced jobs of the last day, with their counts.
     *
     * @param  array|null  $totals
     * @return array
     */
    public function debounces(?array $totals = null)
    {
        $jobs = [];

        foreach ($totals ?? $this->totals() as $field => $count) {
            if (str_starts_with($field, 'debounce|')) {
                $outcome = substr($field, strrpos($field, '|') + 1);
                $job = substr($field, 9, -strlen($outcome) - 1);

                $jobs[$job] ??= ['job' => $job, 'counts' => ['queued' => 0, 'superseded' => 0, 'forced' => 0]];
                $jobs[$job]['counts'][$outcome] = $count;
            }
        }

        return collect($jobs)->sortKeys()->values()->all();
    }

    /**
     * Get the number of skipped dispatches of each job in the last day, most skipped first.
     *
     * @param  array|null  $totals
     * @return array
     */
    public function skippedByJob(?array $totals = null)
    {
        $jobs = [];

        foreach ($totals ?? $this->totals() as $field => $count) {
            if (str_starts_with($field, 'skipped|')) {
                $jobs[] = ['job' => substr($field, 8), 'count' => $count];
            }
        }

        return collect($jobs)->sortByDesc('count')->values()->all();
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
