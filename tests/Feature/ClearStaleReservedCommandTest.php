<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\StaleReservedJobs;
use Laravel\Horizon\Tests\IntegrationTest;

class ClearStaleReservedCommandTest extends IntegrationTest
{
    public function test_stale_jobs_are_cleared_from_the_jobs_in_progress()
    {
        [$live, $stale, $payload] = $this->reserveLiveAndStaleJobs();

        $this->artisan('horizon:clear-stale-reserved')
            ->expectsOutputToContain('1 stale job cleared.')
            ->assertExitCode(0);

        $this->assertNotNull(Redis::connection('horizon')->zscore('reserved_jobs', $live));
        $this->assertNull(Redis::connection('horizon')->zscore('reserved_jobs', $stale));
        $this->assertSame('reserved', Redis::connection('horizon')->hget($live, 'status'));
        $this->assertSame(['pending', null, null, $payload], array_values(
            Redis::connection('horizon')->hmget($stale, ['status', 'pid', 'host', 'payload'])
        ));

        // Laravel's own queues are left alone...
        $this->assertSame(1, Redis::connection()->zcard('queues:default:reserved'));
    }

    public function test_a_dry_run_only_counts_the_stale_jobs()
    {
        [$live, $stale] = $this->reserveLiveAndStaleJobs();

        $this->artisan('horizon:clear-stale-reserved', ['--dry-run' => true])
            ->expectsOutputToContain('1 stale job would be cleared.')
            ->assertExitCode(0);

        $this->assertNotNull(Redis::connection('horizon')->zscore('reserved_jobs', $stale));
        $this->assertSame('reserved', Redis::connection('horizon')->hget($stale, 'status'));
    }

    public function test_stale_jobs_beyond_the_first_page_are_cleared()
    {
        for ($i = 0; $i < 55; $i++) {
            Queue::push(new Jobs\BasicJob);
            Queue::connection('redis')->pop('default');
        }

        Redis::connection()->del('queues:default:reserved');

        $this->assertSame(55, resolve(StaleReservedJobs::class)->clear());
        $this->assertSame(0, resolve(JobRepository::class)->countReserved());
    }

    public function test_jobs_reserved_again_since_they_were_found_stale_are_kept()
    {
        [$live, $stale] = $this->reserveLiveAndStaleJobs();

        $found = resolve(StaleReservedJobs::class)->find();

        // Another worker reserves the job again before it is cleared...
        usleep(2000);
        resolve(JobRepository::class)->reserved('redis', 'default', new JobPayload(
            Redis::connection('horizon')->hget($stale, 'payload')
        ));

        $this->assertSame(0, resolve(StaleReservedJobs::class)->clear($found));
        $this->assertNotNull(Redis::connection('horizon')->zscore('reserved_jobs', $stale));
        $this->assertSame('reserved', Redis::connection('horizon')->hget($stale, 'status'));
    }

    public function test_jobs_finished_since_they_were_found_stale_are_kept()
    {
        [$live, $stale, $payload] = $this->reserveLiveAndStaleJobs();

        $found = resolve(StaleReservedJobs::class)->find();

        resolve(JobRepository::class)->completed(new JobPayload($payload));

        $this->assertSame(0, resolve(StaleReservedJobs::class)->clear($found));
        $this->assertSame('completed', Redis::connection('horizon')->hget($stale, 'status'));
    }

    /**
     * Reserve a job that is still running and a job whose reservation Laravel no longer holds.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    protected function reserveLiveAndStaleJobs()
    {
        $stale = Queue::push(new Jobs\BasicJob);
        $payload = Queue::connection('redis')->pop('default')->getReservedJob();

        $live = Queue::push(new Jobs\BasicJob);
        Queue::connection('redis')->pop('default');

        Redis::connection()->zrem('queues:default:reserved', $payload);

        return [$live, $stale, $payload];
    }
}
