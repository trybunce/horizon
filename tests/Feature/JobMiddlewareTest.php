<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\ThrottlesExceptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Locks\InsightRepository;
use Laravel\Horizon\Locks\LockStats;
use Laravel\Horizon\Middleware\WithoutOverlapping;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\IntegrationTest;

class JobMiddlewareTest extends IntegrationTest
{
    use CapturesJobLogs;

    protected function setUp(): void
    {
        parent::setUp();

        InsightRepository::resumeWrites();

        Jobs\MiddlewareJob::$ran = 0;
        Jobs\MiddlewareJob::$locksWhileRunning = [];

        RateLimiter::for('test', fn () => Limit::perMinute(1));
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);
    }

    public function test_rate_limited_release_has_its_reason()
    {
        Queue::push(new Jobs\MiddlewareJob('rate_limited'));
        $id = Queue::push(new Jobs\MiddlewareJob('rate_limited'));

        $this->work(2);

        $this->assertSame(1, Jobs\MiddlewareJob::$ran);
        $this->assertSame('rate_limited', $this->releasedRecord($id)['context']['reason']);

        $limit = $this->limit('rate_limited', 'test');

        $this->assertSame(1, $limit['released']);
        $this->assertSame(0, $limit['dropped']);
        $this->assertSame(1, $limit['config']['limit']);
        $this->assertSame(60, $limit['config']['window']);
    }

    public function test_rate_limited_drop_is_logged()
    {
        Queue::push(new Jobs\MiddlewareJob('rate_limited_drop'));
        $id = Queue::push(new Jobs\MiddlewareJob('rate_limited_drop'));

        $this->work(2);

        $record = $this->recordFor('job.rate_limited_dropped');

        $this->assertSame('warning', $record['level']);
        $this->assertSame($id, $record['context']['job_id']);
        $this->assertSame('test', $record['context']['limiter']);
        $this->assertSame(1, $this->limit('rate_limited', 'test')['dropped']);
    }

    public function test_rate_limited_with_redis_release_has_its_reason()
    {
        if (! method_exists(RateLimited::class, 'releaseAfter')) {
            $this->markTestSkipped('Requires Laravel 12.13 or newer.');
        }

        Queue::push(new Jobs\MiddlewareJob('rate_limited_redis'));
        $id = Queue::push(new Jobs\MiddlewareJob('rate_limited_redis'));

        $this->work(2);

        $released = $this->releasedRecord($id);

        $this->assertSame('rate_limited', $released['context']['reason']);
        $this->assertSame(30, $released['context']['delay']);
        $this->assertSame(30, $this->limit('rate_limited', 'test')['config']['release_after']);
    }

    public function test_framework_middleware_is_unaffected()
    {
        Queue::push(new Jobs\MiddlewareJob('framework_rate_limited'));
        $id = Queue::push(new Jobs\MiddlewareJob('framework_rate_limited'));

        $this->work(2);

        $this->assertSame('released', $this->releasedRecord($id)['context']['reason']);
        $this->assertSame([], app(LockStats::class)->limits());
    }

    public function test_overlapping_release_has_its_reason()
    {
        Cache::lock($this->overlapKey(), 0, 'other-worker')->get();

        $id = Queue::push(new Jobs\MiddlewareJob('overlap'));

        $this->work();

        $this->assertSame(0, Jobs\MiddlewareJob::$ran);
        $this->assertSame('without_overlapping', $this->releasedRecord($id)['context']['reason']);
        $this->assertSame(1, $this->limit('overlap', 'shared')['released']);
        $this->assertSame(300, $this->limit('overlap', 'shared')['config']['expire_after']);
    }

    public function test_overlapping_drop_is_logged()
    {
        Cache::lock($this->overlapKey(), 0, 'other-worker')->get();

        $id = Queue::push(new Jobs\MiddlewareJob('overlap_drop'));

        $this->work();

        $record = $this->recordFor('job.overlap_dropped');

        $this->assertSame('warning', $record['level']);
        $this->assertSame($id, $record['context']['job_id']);
        $this->assertSame(1, $this->limit('overlap', 'shared')['dropped']);
    }

    public function test_overlap_lock_is_in_the_lock_index_while_the_job_runs()
    {
        $id = Queue::push(new Jobs\MiddlewareJob('overlap'));

        $this->work();

        $locks = Jobs\MiddlewareJob::$locksWhileRunning;

        $this->assertCount(1, $locks);
        $this->assertSame('overlap', $locks[0]['kind']);
        $this->assertSame('held', $locks[0]['state']);
        $this->assertSame($this->overlapKey(), $locks[0]['key']);
        $this->assertSame($id, $locks[0]['job_id']);
        $this->assertNotNull($locks[0]['expires_at']);
        $this->assertSame(0, Redis::connection('horizon')->hlen('lock_index_entries'));
    }

    public function test_caught_exception_and_open_throttle_have_their_reasons()
    {
        $id = Queue::push(new Jobs\MiddlewareJob('throttle', true));

        $this->work();

        $released = $this->releasedRecord($id);

        $this->assertSame('throttled_exception', $released['context']['reason']);
        $this->assertSame('RuntimeException', $released['context']['exception']);
        $this->assertSame('Upstream failed', $released['context']['message']);
        $this->assertStringContainsString('MiddlewareJob.php:', $released['context']['location']);

        $attempts = json_decode(Redis::connection('horizon')->hget($id, 'previous_attempts'), true);

        $this->assertSame('throttled_exception', $attempts[0]['type']);
        $this->assertSame('Upstream failed', $attempts[0]['message']);

        $this->work();

        $this->assertSame('exceptions_throttled', $this->records()[count($this->records()) - 1]['context']['reason']);
        $this->assertSame(1, Jobs\MiddlewareJob::$ran);

        $limit = $this->limit('throttle', Jobs\MiddlewareJob::class);

        $this->assertSame(2, $limit['released']);
        $this->assertSame(1, $limit['exceptions']);
        $this->assertSame('Upstream failed', $limit['last_exception']['message']);
        $this->assertSame(1, $limit['config']['limit']);
        $this->assertSame(60, $limit['config']['window']);
    }

    public function test_throttled_exception_with_redis_has_its_reason()
    {
        $id = Queue::push(new Jobs\MiddlewareJob('throttle_redis', true));

        $this->work();

        $this->assertSame('throttled_exception', $this->releasedRecord($id)['context']['reason']);
        $this->assertSame(1, $this->limit('throttle', 'upstream')['exceptions']);
    }

    public function test_deleted_throttled_exception_is_logged()
    {
        if (! method_exists(ThrottlesExceptions::class, 'deleteWhen')) {
            $this->markTestSkipped('Requires Laravel 12.14 or newer.');
        }

        $id = Queue::push(new Jobs\MiddlewareJob('throttle_delete', true));

        $this->work();

        $record = $this->recordFor('job.throttled_exception_deleted');

        $this->assertSame('warning', $record['level']);
        $this->assertSame($id, $record['context']['job_id']);
        $this->assertSame('RuntimeException', $record['context']['exception']);
        $this->assertSame(1, $this->limit('throttle', Jobs\MiddlewareJob::class)['dropped']);
    }

    public function test_superseded_debounced_job_is_logged_and_kept_out_of_the_completed_list()
    {
        if (! class_exists('Illuminate\Queue\Events\JobDebounced')) {
            $this->markTestSkipped('Requires Laravel 13.6 or newer.');
        }

        $ids = [];

        Event::listen(JobPending::class, function ($event) use (&$ids) {
            $ids[] = $event->payload->id();
        });

        Jobs\DebouncedJob::dispatch();
        Jobs\DebouncedJob::dispatch();

        [$first, $second] = $ids;

        $this->travel(11)->seconds();
        $this->work(2);

        $record = $this->recordFor('job.debounced');

        $this->assertSame('info', $record['level']);
        $this->assertSame($first, $record['context']['job_id']);
        $this->assertSame([$second], app(JobRepository::class)->getCompleted()->pluck('id')->all());
        $this->assertNotContains($first, collect($this->records())->where('event', 'job.completed')->pluck('context.job_id')->all());

        $this->assertSame(
            ['queued' => 2, 'superseded' => 1, 'forced' => 0],
            collect(app(LockStats::class)->debounces())->firstWhere('job', Jobs\DebouncedJob::class)['counts']
        );
    }

    public function test_debounced_job_forced_by_its_max_wait_is_counted()
    {
        if (! class_exists('Illuminate\Queue\Events\JobDebounced')) {
            $this->markTestSkipped('Requires Laravel 13.6 or newer.');
        }

        Jobs\MaxWaitDebouncedJob::dispatch();
        Jobs\MaxWaitDebouncedJob::dispatch();

        $this->assertSame(
            ['queued' => 2, 'superseded' => 0, 'forced' => 1],
            collect(app(LockStats::class)->debounces())->firstWhere('job', Jobs\MaxWaitDebouncedJob::class)['counts']
        );
    }

    protected function releasedRecord($id)
    {
        return collect($this->records())->first(
            fn ($record) => $record['event'] === 'job.released' && $record['context']['job_id'] === $id
        );
    }

    protected function limit($type, $name)
    {
        return collect(app(LockStats::class)->limits())
            ->first(fn ($limit) => $limit['type'] === $type && $limit['name'] === $name);
    }

    protected function overlapKey()
    {
        return (new WithoutOverlapping('shared'))->getLockKey(new Jobs\MiddlewareJob('overlap'));
    }
}
