<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\StaleReservedJobs;
use Laravel\Horizon\Tests\IntegrationTest;

class StaleReservedJobsTest extends IntegrationTest
{
    public function test_jobs_their_queue_still_holds_as_reserved_are_not_stale()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::connection('redis')->pop('default');

        $this->assertSame([false], $this->staleFlags());
    }

    public function test_jobs_their_queue_no_longer_holds_as_reserved_are_stale()
    {
        Queue::push(new Jobs\BasicJob);
        $job = Queue::connection('redis')->pop('default');

        Queue::push(new Jobs\BasicJob);
        Queue::connection('redis')->pop('default');

        // The worker died and the reservation was put back without Horizon noticing...
        Redis::connection()->zrem('queues:default:reserved', $job->getReservedJob());

        $flags = $this->staleFlags(true);

        $this->assertTrue($flags[$job->getJobId()]);
        $this->assertCount(1, array_filter($flags, fn ($stale) => ! $stale));
    }

    public function test_jobs_on_other_queues_are_checked_against_their_own_queue()
    {
        Queue::push(new Jobs\BasicJob, '', 'emails');
        Queue::connection('redis')->pop('emails');

        $this->assertSame([false], $this->staleFlags());

        Redis::connection()->del('queues:emails:reserved');

        $this->assertSame([true], $this->staleFlags());
    }

    public function test_jobs_without_a_stored_payload_are_found_by_their_id()
    {
        $id = Queue::push(new Jobs\BasicJob);
        Queue::connection('redis')->pop('default');

        Redis::connection('horizon')->hdel($id, 'payload');

        $this->assertSame([false], $this->staleFlags());

        Redis::connection()->del('queues:default:reserved');

        $this->assertSame([true], $this->staleFlags());
    }

    public function test_jobs_reserved_for_longer_than_their_connection_allows_are_stale()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::connection('redis')->pop('default');

        // The default "retry_after" is 90 seconds, plus a margin of 60 seconds...
        $this->travel(140)->seconds();

        $this->assertSame([false], $this->staleFlags());

        $this->travel(20)->seconds();

        $this->assertSame([true], $this->staleFlags());
    }

    public function test_jobs_on_connections_that_can_not_be_checked_are_only_stale_once_they_ran_too_long()
    {
        $this->app['config']->set('queue.connections.legacy', ['driver' => 'database', 'retry_after' => 30]);

        resolve(JobRepository::class)->reserved('legacy', 'default', new JobPayload(json_encode([
            'id' => 'legacy-job', 'displayName' => 'App\Jobs\SendEmail', 'attempts' => 1,
        ])));

        $this->assertSame([false], $this->staleFlags());

        $this->travel(2)->minutes();

        $this->assertSame([true], $this->staleFlags());
    }

    public function test_a_single_job_can_be_checked()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::connection('redis')->pop('default');

        $job = resolve(JobRepository::class)->getReserved()->first();

        $this->assertFalse(resolve(StaleReservedJobs::class)->isStale($job));

        Redis::connection()->del('queues:default:reserved');

        $this->assertTrue(resolve(StaleReservedJobs::class)->isStale($job));
        $this->assertFalse(isset($job->stale));
    }

    /**
     * Get the stale flag of each listed job in progress.
     *
     * @param  bool  $keyed
     * @return array
     */
    protected function staleFlags($keyed = false)
    {
        $jobs = resolve(StaleReservedJobs::class)->mark(resolve(JobRepository::class)->getReserved());

        return $keyed
            ? $jobs->pluck('stale', 'id')->all()
            : $jobs->pluck('stale')->all();
    }
}
