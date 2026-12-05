<?php

namespace Laravel\Horizon\Tests\Controller;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\FailureFingerprint;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Jobs\RetryFailureGroup;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs;
use Laravel\Horizon\Tests\Feature\Jobs\DeclinedChargeJob;
use RuntimeException;

class FailureGroupsControllerTest extends ControllerTest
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

    public function test_groups_are_listed_most_recently_seen_first()
    {
        $older = $this->recordFailure('Card declined', 'job-1', 'billing');
        $this->travel(1)->minute();
        $newer = $this->recordFailure('Timed out', 'job-2');

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups');

        $response->assertOk()->assertJsonPath('next_cursor', null);

        $this->assertSame([$newer->hash, $older->hash], array_column($response->json('groups'), 'fingerprint'));
        $this->assertSame([
            'fingerprint' => $older->hash,
            'job' => 'App\Jobs\SendInvoice',
            'exception' => RuntimeException::class,
            'message' => 'Card declined',
            'frame' => 'app/Jobs/SendInvoice.php:12',
            'queues' => ['billing'],
            'count' => 1,
            'first_seen' => static::NOW,
            'last_seen' => static::NOW,
            'state' => 'open',
            'resolved_at' => null,
            'regressed' => false,
            'regressed_at' => null,
            'index' => 1,
        ], collect($response->json('groups.1'))->except('sparkline')->all());
    }

    public function test_listed_groups_have_their_failures_of_the_day_in_ten_minute_buckets()
    {
        $this->recordFailure('Card declined', 'job-1');
        $this->travel(10)->minutes();
        $fingerprint = $this->recordFailure('Card declined', 'job-2');
        $this->recordFailure('Card declined', 'job-3');

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups')->assertOk();

        $this->assertCount(144, $response->json('sparkline_labels'));
        $this->assertSame(static::NOW + 600, last($response->json('sparkline_labels')));
        $this->assertCount(144, $response->json('groups.0.sparkline'));
        $this->assertSame([1, 2], array_slice($response->json('groups.0.sparkline'), -2));
        $this->assertSame($fingerprint->hash, $response->json('groups.0.fingerprint'));
    }

    public function test_groups_are_paginated_by_cursor()
    {
        foreach (range(1, 52) as $number) {
            $this->recordFailure('Failure '.str_repeat('x', $number), 'job-'.$number);
            $this->travel(1)->second();
        }

        $first = $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups')->assertOk();

        $this->assertCount(50, $first->json('groups'));
        $this->assertSame(49, $first->json('next_cursor'));

        $second = $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups?cursor=49')->assertOk();

        $this->assertSame(['Failure x'.str_repeat('x', 1), 'Failure x'], array_column($second->json('groups'), 'message'));
        $this->assertNull($second->json('next_cursor'));
    }

    public function test_groups_can_be_sorted_by_count()
    {
        $twice = $this->recordFailure('Card declined', 'job-1');
        $this->recordFailure('Card declined', 'job-2');
        $this->travel(1)->minute();
        $once = $this->recordFailure('Timed out', 'job-3');

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups?sort=count')->assertOk();

        $this->assertSame([$twice->hash, $once->hash], array_column($response->json('groups'), 'fingerprint'));
        $this->assertSame([2, 1], array_column($response->json('groups'), 'count'));

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups?sort=job')->assertStatus(422);
    }

    public function test_groups_can_be_filtered_by_job_queue_state_and_time_seen()
    {
        $declined = $this->recordFailure('Card declined', 'job-1', 'billing');
        $this->travel(1)->hour();
        $refund = $this->recordFailure('Refund failed', 'job-2', 'default', 'App\Jobs\RefundOrder');
        $timeout = $this->recordFailure('Timed out', 'job-3', 'default');
        app(FailureGroupRepository::class)->resolve($timeout->hash);

        $filter = fn ($query) => array_column($this->actingAs(new Fakes\User)
            ->getJson('/horizon/api/failure-groups?'.$query)
            ->assertOk()
            ->json('groups'), 'fingerprint');

        $this->assertEqualsCanonicalizing([$declined->hash, $timeout->hash], $filter('job=sendinvoice'));
        $this->assertSame([$declined->hash], $filter('queue=billing'));
        $this->assertSame([$timeout->hash], $filter('state=resolved'));
        $this->assertEqualsCanonicalizing([$refund->hash, $declined->hash], $filter('state=open'));
        $this->assertEqualsCanonicalizing([$refund->hash, $timeout->hash], $filter('since='.(static::NOW + 3600)));
        $this->assertSame([$refund->hash], $filter('since='.(static::NOW + 3600).'&sort=count&state=open'));
        $this->assertSame([], $filter('job=sendinvoice&queue=billing&state=resolved'));

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups?state=closed')->assertStatus(422);
        $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups?since=yesterday')->assertStatus(422);
    }

    public function test_a_group_is_shown_with_its_latest_failed_job_decoded_like_the_failed_job_screen()
    {
        Queue::push(new DeclinedChargeJob(1));
        $this->work();
        $this->travel(1)->minute();
        $latest = Queue::push(new DeclinedChargeJob(2));
        $this->work();

        $fingerprint = Redis::connection('horizon')->zrange('failure_groups', 0, -1)[0];

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups/'.$fingerprint)->assertOk();

        $response->assertJsonPath('group.fingerprint', $fingerprint)
            ->assertJsonPath('group.count', 2)
            ->assertJsonPath('group.message', 'Card for invoice 2 was declined')
            ->assertJsonPath('sample.id', $latest)
            ->assertJsonPath('sample.status', 'failed')
            ->assertJsonPath('sample.arguments', ['invoice' => 2, 'apiToken' => '[hidden]'])
            ->assertJsonPath('sample.payload.displayName', DeclinedChargeJob::class)
            ->assertJsonPath('sample.retried_by', []);

        $this->assertStringStartsWith('RuntimeException: Card for invoice 2 was declined', $response->json('sample.exception'));
    }

    public function test_the_sample_job_has_its_unique_lock_redacted_and_skips_jobs_that_are_gone()
    {
        $jobs = app(JobRepository::class);

        $jobs->failed(new RuntimeException('Card declined'), 'redis', 'default', new JobPayload(json_encode([
            'id' => 'job-1', 'uuid' => 'job-1', 'displayName' => 'App\Jobs\SendInvoice', 'attempts' => 1, 'data' => [],
            'uniqueLock' => ['key' => 'invoice:ada@example.com', 'owner' => 'secret-owner'],
        ])));

        $fingerprint = $this->recordFailure('Card declined', 'job-1');
        $this->travel(1)->minute();
        $this->recordFailure('Card declined', 'job-2');

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups/'.$fingerprint->hash)->assertOk();

        $response->assertJsonPath('sample.id', 'job-1');
        $this->assertArrayNotHasKey('uniqueLock', $response->json('sample.payload'));
        $this->assertStringNotContainsString('secret-owner', $response->getContent());

        $jobs->deleteFailed('job-1');

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups/'.$fingerprint->hash)
            ->assertOk()
            ->assertJsonPath('sample', null);
    }

    public function test_a_group_is_shown_with_a_page_of_its_jobs_and_its_failures_of_the_day()
    {
        $jobs = app(JobRepository::class);

        foreach (range(1, 52) as $number) {
            $jobs->failed(new RuntimeException('Card declined'), 'redis', 'billing', new JobPayload(json_encode([
                'id' => 'job-'.$number, 'uuid' => 'job-'.$number, 'displayName' => 'App\Jobs\SendInvoice', 'attempts' => 1, 'data' => [],
            ])));

            $fingerprint = $this->recordFailure('Card declined', 'job-'.$number, 'billing');
            $this->travel(1)->second();
        }

        $jobs->storeRetryReference('job-52', 'retry-1');
        $jobs->deleteFailed('job-51');

        $first = $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups/'.$fingerprint->hash)->assertOk();

        $this->assertSame(52, $first->json('total_jobs'));
        $this->assertSame(50, $first->json('next_cursor'));
        $this->assertCount(49, $first->json('jobs'));
        $this->assertSame(['job-52', 'job-50'], array_column(array_slice($first->json('jobs'), 0, 2), 'id'));
        $this->assertSame(['connection' => 'redis', 'queue' => 'billing', 'status' => 'failed', 'retries' => 1], collect($first->json('jobs.0'))->only(['connection', 'queue', 'status', 'retries'])->all());
        $this->assertCount(144, $first->json('sparkline.labels'));
        $this->assertSame(52, array_sum($first->json('sparkline.counts')));

        $second = $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups/'.$fingerprint->hash.'?cursor=50')->assertOk();

        $this->assertSame(['job-2', 'job-1'], array_column($second->json('jobs'), 'id'));
        $this->assertNull($second->json('next_cursor'));
    }

    public function test_retrying_a_group_queues_a_job_that_retries_each_failed_job_once()
    {
        $first = $this->failJob(new DeclinedChargeJob(1));
        $retried = $this->failJob(new DeclinedChargeJob(2));
        $third = $this->failJob(new DeclinedChargeJob(3));
        app(JobRepository::class)->storeRetryReference($retried, 'earlier-retry');

        $fingerprint = Redis::connection('horizon')->zrange('failure_groups', 0, -1)[0];

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/failure-groups/'.$fingerprint.'/retry')
            ->assertStatus(202)
            ->assertExactJson(['queued' => 3]);

        $this->assertSame([RetryFailureGroup::class], array_column($this->queued(), 'displayName'));

        $this->work();

        $this->assertEqualsCanonicalizing([$first, $third], array_column($this->queued(), 'retry_of'));

        $this->actingAs(new Fakes\User)->postJson('/horizon/api/failure-groups/'.$fingerprint.'/retry')->assertStatus(202);
        $this->work();

        $this->assertCount(2, $this->queued());
    }

    public function test_retrying_a_group_can_be_limited_to_the_jobs_that_failed_since_a_time()
    {
        $this->failJob(new DeclinedChargeJob(1));
        $this->travel(1)->minute();
        $recent = $this->failJob(new DeclinedChargeJob(2));

        $fingerprint = Redis::connection('horizon')->zrange('failure_groups', 0, -1)[0];

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/failure-groups/'.$fingerprint.'/retry', ['since' => static::NOW + 30])
            ->assertStatus(202)
            ->assertExactJson(['queued' => 1]);

        $this->work();

        $this->assertSame([$recent], array_column($this->queued(), 'retry_of'));

        $this->actingAs(new Fakes\User)->postJson('/horizon/api/failure-groups/'.$fingerprint.'/retry', ['since' => 'today'])->assertStatus(422);
        $this->actingAs(new Fakes\User)->postJson('/horizon/api/failure-groups/'.sha1('missing').'/retry')->assertNotFound();
        $this->actingAs(new Fakes\User)->postJson('/horizon/api/failure-groups/missing/retry')->assertStatus(422);
    }

    public function test_forgetting_a_group_deletes_its_failed_jobs_everywhere_and_logs_who_did_it()
    {
        $this->useFailedJobTable();
        Log::spy();

        $first = $this->failJob(new DeclinedChargeJob(1));
        $second = $this->failJob(new DeclinedChargeJob(2));
        $other = $this->failJob(new Jobs\FailingJob);

        foreach ([$first, $second, $other] as $id) {
            app('queue.failer')->log('redis', 'default', app(JobRepository::class)->getJobs([$id])->first()->payload, new RuntimeException('Failed'));
        }

        $fingerprint = Redis::connection('horizon')->hget($first, 'fingerprint');

        $this->actingAs((new Fakes\User)->forceFill(['email' => 'ada@example.com']))
            ->deleteJson('/horizon/api/failure-groups/'.$fingerprint)
            ->assertOk()
            ->assertExactJson(['forgotten' => 2]);

        $this->assertSame([$other], Redis::connection('horizon')->zrange('failed_jobs', 0, -1));
        $this->assertSame([$other], DB::connection('testing')->table('failed_jobs')->pluck('uuid')->all());
        $this->assertNull(app(FailureGroupRepository::class)->find($fingerprint));
        $this->assertSame(0, Redis::connection('horizon')->exists('failure_group:'.$fingerprint.':jobs'));
        $this->assertSame(1, Redis::connection('horizon')->zcard('failure_groups'));

        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => $message === "[ada@example.com] forgot the failure group [{$fingerprint}] of [".DeclinedChargeJob::class.'] and its 2 failed jobs'
            && $context['event'] === 'failure_group.forgotten'
            && $context['user'] === 'ada@example.com'
            && $context['forgotten'] === 2);

        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/failure-groups/'.$fingerprint)->assertNotFound();
        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/failure-groups/missing')->assertStatus(422);
    }

    public function test_groups_can_be_resolved_and_reopened()
    {
        $fingerprint = $this->recordFailure('Card declined', 'job-1');
        $this->travel(1)->minute();

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/failure-groups/'.$fingerprint->hash.'/resolve')
            ->assertOk()
            ->assertJsonPath('group.state', 'resolved')
            ->assertJsonPath('group.resolved_at', static::NOW + 60);

        $this->actingAs(new Fakes\User)
            ->deleteJson('/horizon/api/failure-groups/'.$fingerprint->hash.'/resolve')
            ->assertOk()
            ->assertJsonPath('group.state', 'open')
            ->assertJsonPath('group.resolved_at', null);

        $this->actingAs(new Fakes\User)->postJson('/horizon/api/failure-groups/'.sha1('missing').'/resolve')->assertNotFound();
        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/failure-groups/'.sha1('missing').'/resolve')->assertNotFound();
        $this->actingAs(new Fakes\User)->postJson('/horizon/api/failure-groups/ABC/resolve')->assertStatus(422);
    }

    public function test_an_unknown_group_is_not_found_and_an_invalid_fingerprint_is_refused()
    {
        $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups/'.sha1('missing'))->assertNotFound();

        foreach (['abc', strtoupper(sha1('missing')), sha1('missing').'0'] as $fingerprint) {
            $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups/'.$fingerprint)
                ->assertStatus(422)
                ->assertJsonValidationErrors('fingerprint');
        }
    }

    public function test_the_api_is_not_found_when_failure_groups_are_disabled()
    {
        config(['horizon.failure_groups.enabled' => false]);

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups')->assertNotFound();
    }

    /**
     * Store the queue's failed jobs in a table of an in-memory database.
     *
     * @return void
     */
    protected function useFailedJobTable()
    {
        config([
            'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'],
        ]);

        $this->app->forgetInstance('queue.failer');

        Schema::connection('testing')->create('failed_jobs', function ($table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    /**
     * Push the given job onto the default queue and run it until it fails.
     *
     * @param  mixed  $job
     * @return string
     */
    protected function failJob($job)
    {
        $id = Queue::push($job);

        $this->work();

        return $id;
    }

    /**
     * Get the decoded payloads of the jobs waiting on the default queue.
     *
     * @return array<int, array>
     */
    protected function queued()
    {
        return array_map(fn ($payload) => json_decode($payload, true), Redis::connection()->lrange('queues:default', 0, -1));
    }

    /**
     * Record a failure of the given job with the given message.
     *
     * @param  string  $message
     * @param  string  $id
     * @param  string  $queue
     * @param  string  $job
     * @return \Laravel\Horizon\FailureFingerprint
     */
    protected function recordFailure($message, $id, $queue = 'default', $job = 'App\Jobs\SendInvoice')
    {
        $fingerprint = new FailureFingerprint($job, RuntimeException::class, $message, 'app/Jobs/SendInvoice.php:12');

        app(FailureGroupRepository::class)->record($fingerprint, $id, $queue);

        return $fingerprint;
    }
}
