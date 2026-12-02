<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\TrendRepository;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Listeners\RecordTrends;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Repositories\RedisTrendRepository;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;

class TrendsTest extends IntegrationTest
{
    /**
     * The start of an interval bucket of 15 minutes.
     *
     * @var int
     */
    protected $bucket = 1699999200;

    protected function setUp(): void
    {
        parent::setUp();

        $supervisors = Mockery::mock(SupervisorRepository::class);
        $supervisors->shouldReceive('all')->andReturn([
            (object) ['processes' => ['redis:default' => 1, 'redis:high,low' => 1]],
        ]);
        $this->app->instance(SupervisorRepository::class, $supervisors);

        $this->travelToSecond($this->bucket + 450);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_samples_are_stored_in_aligned_interval_buckets()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob);
        $this->ready('low', $this->bucket + 400);

        $this->assertTrue(resolve(TrendRepository::class)->sample());

        $trends = resolve(TrendRepository::class)->get();

        $this->assertCount(96, $trends['labels']);
        $this->assertSame($this->bucket, end($trends['labels']));
        $this->assertSame($this->bucket - 95 * 900, $trends['labels'][0]);
        $this->assertSame(['default', 'high', 'low'], array_keys((array) $trends['workload']));
        $this->assertSame(2, $trends['workload']->default[95]);
        $this->assertSame(0, $trends['workload']->high[95]);
        $this->assertSame(1, $trends['workload']->low[95]);
        $this->assertEquals(50, $trends['wait']->low[95]);
        $this->assertEquals(0, $trends['wait']->default[95]);
        $this->assertSame(0, $trends['failures']->default[95]);
    }

    public function test_only_one_sample_is_taken_per_bucket_across_masters()
    {
        Queue::push(new Jobs\BasicJob);

        $this->assertTrue(resolve(TrendRepository::class)->sample());
        $this->assertFalse(resolve(TrendRepository::class)->sample());

        Queue::push(new Jobs\BasicJob);
        $this->assertFalse(app()->make(RedisTrendRepository::class)->sample());

        $this->assertSame(1, resolve(TrendRepository::class)->get()['workload']->default[95]);

        $this->travelToSecond($this->bucket + 900);
        $this->assertTrue(resolve(TrendRepository::class)->sample());

        $workload = resolve(TrendRepository::class)->get()['workload']->default;
        $this->assertSame([1, 2], array_slice($workload, -2));
    }

    public function test_missing_samples_are_null_instead_of_zero()
    {
        $this->assertTrue(resolve(TrendRepository::class)->sample());

        $this->travelToSecond($this->bucket + 900);
        resolve(TrendRepository::class)->recordFailure('default');

        $this->travelToSecond($this->bucket + 1800);
        $this->assertTrue(resolve(TrendRepository::class)->sample());

        $trends = resolve(TrendRepository::class)->get();

        $this->assertSame([null, 0, null, 0], array_slice($trends['workload']->default, -4));
        $this->assertSame([null, 0, null, 0], array_slice($trends['wait']->default, -4));
        $this->assertSame([null, 0, 1, 0], array_slice($trends['failures']->default, -4));
    }

    public function test_buckets_older_than_the_retention_are_pruned()
    {
        config(['horizon.trends' => ['interval' => 30, 'retention' => 1]]);

        $this->travelToSecond($this->bucket);
        resolve(TrendRepository::class)->recordFailure('default');
        $this->assertTrue(resolve(TrendRepository::class)->sample());

        $this->travelToSecond($this->bucket + 3600);
        $this->assertTrue(resolve(TrendRepository::class)->sample());

        $connection = Redis::connection('horizon');

        $this->assertSame([], array_filter($connection->hkeys('trends:workload'), fn ($field) => str_starts_with($field, $this->bucket.':')));
        $this->assertSame([], $connection->hkeys('trends:failures'));
        $this->assertCount(1, $connection->zrange('trends:buckets', 0, -1));

        $trends = resolve(TrendRepository::class)->get();

        $this->assertSame([$this->bucket + 1800, $this->bucket + 3600], $trends['labels']);
        $this->assertSame([null, 0], $trends['workload']->default);
    }

    public function test_masters_sample_while_looping_and_failures_are_counted()
    {
        resolve(RecordTrends::class)->handle(new MasterSupervisorLooped(Mockery::mock(MasterSupervisor::class)));

        Queue::push(new Jobs\FailingJob);
        $this->work();

        $trends = resolve(TrendRepository::class)->get();

        $this->assertSame(0, $trends['workload']->default[95]);
        $this->assertSame(1, $trends['failures']->default[95]);
    }

    /**
     * Set the current time to the given UNIX timestamp.
     *
     * @param  int  $timestamp
     * @return void
     */
    protected function travelToSecond($timestamp)
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($timestamp));
    }

    /**
     * Put a job pushed at the given time on the given ready queue.
     *
     * @param  string  $queue
     * @param  int  $pushedAt
     * @return void
     */
    protected function ready($queue, $pushedAt)
    {
        Redis::connection('default')->rpush('queues:'.$queue, json_encode([
            'uuid' => uniqid(),
            'displayName' => 'App\Jobs\Measured',
            'attempts' => 0,
            'pushedAt' => (string) $pushedAt,
        ]));
    }
}
