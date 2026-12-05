<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\FailureFingerprint;
use Laravel\Horizon\Listeners\TrimFailedJobs;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;
use RuntimeException;

class FailureGroupsTest extends IntegrationTest
{
    use CapturesJobLogs;
    /**
     * The time the tests start at.
     */
    const NOW = 1800000000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::createFromTimestamp(static::NOW));
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);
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

    public function test_failed_jobs_keep_their_fingerprint_and_exception_class_and_message()
    {
        $id = $this->failJob(new Jobs\DeclinedChargeJob(str_repeat('x', 1200)));

        $fingerprint = Redis::connection('horizon')->zrange('failure_groups', 0, -1)[0];

        [$stored, $class, $message] = Redis::connection('horizon')->hmget($id, ['fingerprint', 'exception_class', 'exception_message']);

        $this->assertSame($fingerprint, $stored);
        $this->assertSame(RuntimeException::class, $class);
        $this->assertSame(1000, mb_strlen($message));
        $this->assertStringStartsWith('Card for invoice xxx', $message);
        $this->assertSame(1000, mb_strlen(app(FailureGroupRepository::class)->find($fingerprint)->message));
        $this->assertSame('failed', Redis::connection('horizon')->hget($id, 'status'));
        $this->assertGreaterThan(0, Redis::connection('horizon')->ttl($id));
    }

    public function test_a_new_group_is_logged_as_a_warning()
    {
        $id = $this->failJob(new Jobs\DeclinedChargeJob(1));
        $this->failJob(new Jobs\DeclinedChargeJob(2));

        $fingerprint = Redis::connection('horizon')->zrange('failure_groups', 0, -1)[0];

        $records = collect($this->records())->where('event', 'failure_group.new')->values();

        $this->assertCount(1, $records);
        $this->assertSame('warning', $records[0]['level']);
        $this->assertSame("[job:{$id}] started the new failure group [{$fingerprint}] (RuntimeException)", $records[0]['message']);
        $this->assertSame([
            'event' => 'failure_group.new',
            'job_id' => $id,
            'job' => Jobs\DeclinedChargeJob::class,
            'connection' => 'redis',
            'queue' => 'default',
            'fingerprint' => $fingerprint,
            'exception' => RuntimeException::class,
            'message' => 'Card for invoice 1 was declined',
        ], $records[0]['context']);
    }

    public function test_a_resolved_group_that_fails_again_is_reopened_as_a_regression_and_logged()
    {
        $this->failJob(new Jobs\DeclinedChargeJob(1));

        $fingerprint = Redis::connection('horizon')->zrange('failure_groups', 0, -1)[0];

        app(FailureGroupRepository::class)->resolve($fingerprint);
        $this->travel(5)->minutes();
        $id = $this->failJob(new Jobs\DeclinedChargeJob(2));

        $group = app(FailureGroupRepository::class)->find($fingerprint);

        $this->assertSame('open', $group->state);
        $this->assertTrue($group->regressed);
        $this->assertSame(static::NOW + 300, $group->regressed_at);
        $this->assertSame(0, Redis::connection('horizon')->zcard('failure_groups:resolved'));

        $record = $this->recordFor('failure_group.regressed');

        $this->assertSame('warning', $record['level']);
        $this->assertSame("[job:{$id}] reopened the resolved failure group [{$fingerprint}] (RuntimeException)", $record['message']);
        $this->assertSame($fingerprint, $record['context']['fingerprint']);

        $this->failJob(new Jobs\DeclinedChargeJob(3));

        $this->assertCount(1, collect($this->records())->where('event', 'failure_group.regressed'));

        app(FailureGroupRepository::class)->resolve($fingerprint);

        $group = app(FailureGroupRepository::class)->find($fingerprint);

        $this->assertFalse($group->regressed);
        $this->assertNull($group->regressed_at);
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

        foreach (['', ':queues', ':jobs', ':buckets'] as $suffix) {
            $ttl = Redis::connection('horizon')->ttl('failure_group:'.$fingerprint.$suffix);

            $this->assertGreaterThan(3500, $ttl);
            $this->assertLessThanOrEqual(3600, $ttl);
        }
    }

    public function test_failures_are_counted_in_ten_minute_buckets_over_a_day()
    {
        $this->failJob(new Jobs\DeclinedChargeJob(1));
        $this->travel(60)->seconds();
        $this->failJob(new Jobs\DeclinedChargeJob(2));
        $this->travel(640)->seconds();
        $this->failJob(new Jobs\DeclinedChargeJob(3));

        $fingerprint = Redis::connection('horizon')->zrange('failure_groups', 0, -1)[0];

        $sparklines = app(FailureGroupRepository::class)->sparklines([$fingerprint, sha1('missing')]);

        $this->assertCount(144, $sparklines['labels']);
        $this->assertSame(static::NOW + 600, end($sparklines['labels']));
        $this->assertSame(static::NOW + 600 - 143 * 600, $sparklines['labels'][0]);
        $this->assertSame([2, 1], array_slice($sparklines['counts'][$fingerprint], -2));
        $this->assertSame(3, array_sum($sparklines['counts'][$fingerprint]));
        $this->assertSame(array_fill(0, 144, 0), $sparklines['counts'][sha1('missing')]);
    }

    public function test_buckets_older_than_a_day_are_dropped_when_the_group_fails_again()
    {
        $this->failJob(new Jobs\DeclinedChargeJob(1));
        $this->travel(144 * 600)->seconds();
        $this->failJob(new Jobs\DeclinedChargeJob(2));

        $fingerprint = Redis::connection('horizon')->zrange('failure_groups', 0, -1)[0];

        $this->assertEquals([static::NOW + 144 * 600], Redis::connection('horizon')->hkeys('failure_group:'.$fingerprint.':buckets'));
    }

    public function test_trimming_removes_jobs_older_than_the_failed_retention_and_deletes_empty_groups()
    {
        config(['horizon.trim.failed' => 60]);

        $groups = app(FailureGroupRepository::class);

        $groups->record($old = $this->fingerprint('Old'), 'old-1', 'default');
        $groups->record($mixed = $this->fingerprint('Mixed'), 'mixed-1', 'default');
        $this->travel(50)->minutes();
        $groups->record($mixed, 'mixed-2', 'default');
        $groups->record($emptied = $this->fingerprint('Emptied'), 'emptied-1', 'default');
        Redis::connection('horizon')->zrem('failure_group:'.$emptied->hash.':jobs', 'emptied-1');
        $this->travel(20)->minutes();

        (new TrimFailedJobs)->handle(new MasterSupervisorLooped(Mockery::mock(MasterSupervisor::class)));

        $this->assertSame([$mixed->hash], Redis::connection('horizon')->zrange('failure_groups', 0, -1));
        $this->assertSame(['mixed-2'], Redis::connection('horizon')->zrange('failure_group:'.$mixed->hash.':jobs', 0, -1));

        foreach ([$old, $emptied] as $fingerprint) {
            foreach (['', ':jobs', ':queues', ':buckets'] as $suffix) {
                $this->assertSame(0, Redis::connection('horizon')->exists('failure_group:'.$fingerprint->hash.$suffix));
            }
        }
    }

    public function test_trimming_drops_sparkline_buckets_older_than_a_day()
    {
        $groups = app(FailureGroupRepository::class);

        $groups->record($fingerprint = $this->fingerprint('Daily'), 'job-1', 'default');
        $this->travel(25)->hours();
        $groups->record($fingerprint, 'job-2', 'default');

        app(FailureGroupRepository::class)->trim();

        $this->assertEquals([static::NOW + 25 * 3600], Redis::connection('horizon')->hkeys('failure_group:'.$fingerprint->hash.':buckets'));
    }

    public function test_the_least_recently_seen_groups_are_dropped_beyond_the_limit()
    {
        config(['horizon.failure_groups.max_groups' => 2]);

        $groups = app(FailureGroupRepository::class);

        foreach (['First', 'Second', 'Third', 'Second', 'Fourth'] as $message) {
            $groups->record($this->fingerprint($message), 'job-'.$message, 'default');
            $this->travel(1)->minute();
        }

        $this->assertSame([$this->fingerprint('Second')->hash, $this->fingerprint('Fourth')->hash], Redis::connection('horizon')->zrange('failure_groups', 0, -1));
        $this->assertEqualsCanonicalizing([$this->fingerprint('Second')->hash, $this->fingerprint('Fourth')->hash], Redis::connection('horizon')->zrange('failure_groups:count', 0, -1));
        $this->assertNull($groups->find($this->fingerprint('Third')->hash));
        $this->assertSame(1, Redis::connection('horizon')->exists('job-Third'));

        config(['horizon.failure_groups.max_groups' => 1]);
        $groups->trim();

        $this->assertSame([$this->fingerprint('Fourth')->hash], Redis::connection('horizon')->zrange('failure_groups', 0, -1));

        config(['horizon.failure_groups.max_groups' => 0]);
        $groups->record($this->fingerprint('Fifth'), 'job-Fifth', 'default');

        $this->assertSame(2, Redis::connection('horizon')->zcard('failure_groups'));
    }

    public function test_groups_can_be_resolved_and_reopened()
    {
        $groups = app(FailureGroupRepository::class);

        $groups->record($fingerprint = $this->fingerprint('Declined'), 'job-1', 'default');
        $this->travel(5)->minutes();

        $this->assertTrue($groups->resolve($fingerprint->hash));

        $group = $groups->find($fingerprint->hash);

        $this->assertSame('resolved', $group->state);
        $this->assertSame(static::NOW + 300, $group->resolved_at);
        $this->assertFalse($group->regressed);
        $this->assertEquals(static::NOW, Redis::connection('horizon')->zscore('failure_groups:resolved', $fingerprint->hash));

        $this->assertTrue($groups->reopen($fingerprint->hash));

        $group = $groups->find($fingerprint->hash);

        $this->assertSame('open', $group->state);
        $this->assertNull($group->resolved_at);
        $this->assertSame(0, Redis::connection('horizon')->zcard('failure_groups:resolved'));
        $this->assertEqualsWithDelta(10080 * 60 - 300, Redis::connection('horizon')->ttl('failure_group:'.$fingerprint->hash), 2);

        $this->assertFalse($groups->resolve(sha1('missing')));
        $this->assertFalse($groups->reopen(sha1('missing')));
        $this->assertSame(0, Redis::connection('horizon')->exists('failure_group:'.sha1('missing')));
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
     * Make the fingerprint of a failure with the given message.
     *
     * @param  string  $message
     * @return \Laravel\Horizon\FailureFingerprint
     */
    protected function fingerprint($message)
    {
        return new FailureFingerprint('App\Jobs\SendInvoice', RuntimeException::class, $message, 'app/Jobs/SendInvoice.php:12');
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
