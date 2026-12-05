<?php

namespace Laravel\Horizon\Tests\Unit;

use Laravel\Horizon\RedisInsight\KeyFamilies;
use Laravel\Horizon\Tests\UnitTest;
use PHPUnit\Framework\Attributes\DataProvider;

class KeyFamiliesTest extends UnitTest
{
    #[DataProvider('keys')]
    public function test_each_key_falls_in_its_family($key, $family)
    {
        $this->assertSame($family, KeyFamilies::of($key, ['App\Models\User:1', 'notifications']));
    }

    public static function keys()
    {
        return [
            ['3b5e9f9c-7c1a-4f1e-9a43-0c4f4e8d2b1a', 'jobs'],
            ['1234', 'jobs'],
            ['stopped_job:3b5e9f9c-7c1a-4f1e-9a43-0c4f4e8d2b1a', 'jobs'],
            ['recent_jobs', 'job_lists'],
            ['pending_jobs', 'job_lists'],
            ['recent_failed_jobs', 'job_lists'],
            ['reserved_jobs', 'job_lists'],
            ['delayed_jobs', 'job_lists'],
            ['job_id', 'job_lists'],
            ['failed_jobs:redis:default', 'job_lists'],
            ['monitoring', 'tags'],
            ['App\Models\User:1', 'tags'],
            ['notifications', 'tags'],
            ['failed:App\Models\User:1', 'tags'],
            ['measured_jobs', 'metrics'],
            ['measured_queues', 'metrics'],
            ['job:App\Jobs\SendMail', 'metrics'],
            ['queue:default', 'metrics'],
            ['snapshot:job:App\Jobs\SendMail', 'metrics'],
            ['metrics:snapshot', 'metrics'],
            ['last_snapshot_at', 'metrics'],
            ['trends:workload', 'trends'],
            ['trends:sampled:1700000100', 'trends'],
            ['insights:supervisors:1700000100', 'insights'],
            ['payloads:1700000100', 'insights'],
            ['redis_insight:latest', 'insights'],
            ['lock_index', 'locks'],
            ['lock_stats:1700000100', 'locks'],
            ['schedule:tasks', 'schedule'],
            ['alerts:states', 'alerts'],
            ['masters', 'other'],
            ['supervisor:host-1:supervisor-1', 'other'],
            ['commands:host-1', 'other'],
            ['App\Models\Post:9', 'other'],
        ];
    }
}
