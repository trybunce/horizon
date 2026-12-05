<?php

namespace Laravel\Horizon\RedisInsight;

use Illuminate\Support\Str;

class KeyFamilies
{
    /**
     * The families of Horizon's keys, with their labels.
     *
     * @var array<string, string>
     */
    const FAMILIES = [
        'jobs' => 'Job records',
        'job_lists' => 'Job lists and indexes',
        'tags' => 'Tags',
        'metrics' => 'Metrics and snapshots',
        'trends' => 'Trends',
        'insights' => 'Insights',
        'locks' => 'Locks',
        'schedule' => 'Schedule',
        'alerts' => 'Alerts',
        'other' => 'Other',
    ];

    /**
     * The lists and sorted sets that index Horizon's jobs.
     *
     * @var array<int, string>
     */
    const JOB_LISTS = [
        'recent_jobs', 'pending_jobs', 'completed_jobs', 'silenced_jobs', 'failed_jobs',
        'recent_failed_jobs', 'reserved_jobs', 'delayed_jobs', 'monitored_jobs', 'job_id',
    ];

    /**
     * The key prefixes of each family, checked in order.
     *
     * @var array<string, array<int, string>>
     */
    const PREFIXES = [
        'tags' => ['failed:'],
        'jobs' => ['stopped_job:'],
        'job_lists' => ['failed_jobs:'],
        'metrics' => ['job:', 'queue:', 'task:', 'snapshot:', 'metrics:', 'measured_', 'last_snapshot_at'],
        'trends' => ['trends:'],
        'insights' => ['insights:', 'payloads:', 'redis_insight:'],
        'locks' => ['lock_'],
        'schedule' => ['schedule:'],
        'alerts' => ['alerts:'],
    ];

    /**
     * Get the family of the given key, without Horizon's prefix.
     *
     * A job's record is named after its ID, while a monitored tag's sorted set is named after
     * the tag itself, so the monitored tags are needed to tell them apart from other keys.
     *
     * @param  string  $key
     * @param  array<int, string>  $tags
     * @return string
     */
    public static function of($key, array $tags = [])
    {
        if ($key === 'monitoring' || in_array($key, $tags, true)) {
            return 'tags';
        }

        if (Str::isUuid($key) || ctype_digit($key)) {
            return 'jobs';
        }

        if (in_array($key, static::JOB_LISTS, true)) {
            return 'job_lists';
        }

        foreach (static::PREFIXES as $family => $prefixes) {
            if (Str::startsWith($key, $prefixes)) {
                return $family;
            }
        }

        return 'other';
    }
}
