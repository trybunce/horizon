<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\FailureFingerprint;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;
use RuntimeException;

class FailureGroupsTest extends IntegrationTest
{
    /**
     * The time the tests start at.
     */
    const NOW = 1800000000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::createFromTimestamp(static::NOW));
    }

    public function test_jobs_that_fail_the_same_way_are_grouped()
    {
        $first = $this->failJob(new Jobs\DeclinedChargeJob(1));
        $this->travel(60)->seconds();
        $second = $this->failJob(new Jobs\DeclinedChargeJob(2), 'billing');

        $fingerprints = Redis::connection('horizon')->zrange('failure_groups', 0, -1);

        $this->assertCount(1, $fingerprints);

        $group = app(FailureGroupRepository::class)->find($fingerprints[0]);

        $this->assertSame(Jobs\DeclinedChargeJob::class, $group->job);
        $this->assertSame(RuntimeException::class, $group->exception);
        $this->assertSame('Card for invoice 2 was declined', $group->message);
        $this->assertStringEndsWith('tests/Feature/Jobs/DeclinedChargeJob.php:23', $group->frame);
        $this->assertSame(['billing', 'default'], $group->queues);
        $this->assertSame(2, $group->count);
        $this->assertSame(static::NOW, $group->first_seen);
        $this->assertSame(static::NOW + 60, $group->last_seen);
        $this->assertSame('open', $group->state);
        $this->assertEquals(static::NOW + 60, Redis::connection('horizon')->zscore('failure_groups', $fingerprints[0]));
        $this->assertSame([$first, $second], Redis::connection('horizon')->zrange('failure_group:'.$fingerprints[0].':jobs', 0, -1));
    }

    public function test_jobs_that_fail_differently_are_grouped_apart()
    {
        $this->failJob(new Jobs\DeclinedChargeJob(1));
        $this->failJob(new Jobs\FailingJob);

        $this->assertSame(2, Redis::connection('horizon')->zcard('failure_groups'));
    }

    public function test_nothing_is_grouped_when_failure_groups_are_disabled()
    {
        config(['horizon.failure_groups.enabled' => false]);

        $this->failJob(new Jobs\DeclinedChargeJob(1));

        $this->assertSame(1, $this->failedJobs());
        $this->assertSame(0, Redis::connection('horizon')->zcard('failure_groups'));
    }

    public function test_groups_expire_after_the_failed_job_retention()
    {
        config(['horizon.trim.failed' => 60]);

        $this->failJob(new Jobs\DeclinedChargeJob(1));

        $fingerprint = Redis::connection('horizon')->zrange('failure_groups', 0, -1)[0];

        foreach (['', ':queues', ':jobs'] as $suffix) {
            $ttl = Redis::connection('horizon')->ttl('failure_group:'.$fingerprint.$suffix);

            $this->assertGreaterThan(3500, $ttl);
            $this->assertLessThanOrEqual(3600, $ttl);
        }
    }

    public function test_recording_tells_if_the_failure_started_its_group()
    {
        $groups = app(FailureGroupRepository::class);
        $fingerprint = new FailureFingerprint('App\Jobs\SendInvoice', RuntimeException::class, 'Declined', 'app/Jobs/SendInvoice.php:12');

        $this->assertSame('new', $groups->record($fingerprint, 'job-1', 'default'));
        $this->assertSame('seen', $groups->record($fingerprint, 'job-2', 'default'));
        $this->assertNull($groups->find(sha1('missing')));
    }

    public function test_a_problem_grouping_a_failure_does_not_stop_the_failure_from_being_handled()
    {
        $groups = Mockery::mock(FailureGroupRepository::class);
        $groups->shouldReceive('record')->andThrow(new RuntimeException('Redis is down'));
        $this->app->instance(FailureGroupRepository::class, $groups);

        $this->failJob(new Jobs\DeclinedChargeJob(1));

        $this->assertSame(1, $this->failedJobs());
    }

    /**
     * Push the given job onto the given queue and run it until it fails.
     *
     * @param  mixed  $job
     * @param  string  $queue
     * @return string
     */
    protected function failJob($job, $queue = 'default')
    {
        $id = Queue::push($job, '', $queue);

        $this->worker()->runNextJob('redis', $queue, $this->workerOptions());

        return $id;
    }
}
