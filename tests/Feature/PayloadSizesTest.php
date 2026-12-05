<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Lottery;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\PayloadSizeRepository;
use Laravel\Horizon\Tests\Feature\Concerns\SwitchesRedisClients;
use Laravel\Horizon\Tests\IntegrationTest;
use PHPUnit\Framework\Attributes\DataProvider;

class PayloadSizesTest extends IntegrationTest
{
    use SwitchesRedisClients;

    /**
     * The time the tests are frozen at, the start of a trend bucket.
     */
    const NOW = 1700000100;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::NOW));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Lottery::determineResultNormally();

        parent::tearDown();
    }

    #[DataProvider('redisClients')]
    public function test_payload_sizes_are_recorded_per_job_class_and_queue($client)
    {
        $this->useRedisClient($client);

        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\JobWithArguments(str_repeat('a', 2000), 10, 'secret'));
        Queue::push(new Jobs\JobWithArguments('b', 20, 'secret'), '', 'emails');

        [$basic, $large] = array_map('strlen', Redis::connection('default')->lrange('queues:default', 0, -1));
        [$small] = array_map('strlen', Redis::connection('default')->lrange('queues:emails', 0, -1));

        $sizes = resolve(PayloadSizeRepository::class)->sizes();

        $this->assertSame([
            ['name' => Jobs\JobWithArguments::class, 'count' => 2, 'bytes' => $large + $small, 'average' => (int) round(($large + $small) / 2), 'max' => $large, 'lifetime_max' => $large, 'large' => 0, 'histogram' => [1, 1, 0, 0, 0]],
            ['name' => Jobs\BasicJob::class, 'count' => 1, 'bytes' => $basic, 'average' => $basic, 'max' => $basic, 'lifetime_max' => $basic, 'large' => 0, 'histogram' => [1, 0, 0, 0, 0]],
        ], $sizes['jobs']);

        $this->assertSame([
            ['connection' => 'redis', 'queue' => 'default', 'count' => 2, 'bytes' => $basic + $large, 'average' => (int) round(($basic + $large) / 2), 'max' => $large, 'lifetime_max' => $large, 'large' => 0, 'histogram' => [1, 1, 0, 0, 0]],
            ['connection' => 'redis', 'queue' => 'emails', 'count' => 1, 'bytes' => $small, 'average' => $small, 'max' => $small, 'lifetime_max' => $small, 'large' => 0, 'histogram' => [1, 0, 0, 0, 0]],
        ], $sizes['queues']);
    }

    public function test_payloads_are_counted_in_their_size_class()
    {
        foreach ([50, 5000, 50000, 500000, 1100000] as $length) {
            Queue::push(new Jobs\JobWithArguments(str_repeat('a', $length), 1, 'secret'));
        }

        Queue::push(new Jobs\JobWithArguments(str_repeat('a', 600000), 1, 'secret'));

        $this->assertSame([1, 1, 1, 2, 1], resolve(PayloadSizeRepository::class)->sizes()['jobs'][0]['histogram']);
    }

    public function test_payloads_over_the_warning_size_are_counted_and_listed()
    {
        config(['horizon.payloads.warn_bytes' => 2000]);

        $large = Queue::push(new Jobs\JobWithArguments(str_repeat('a', 3000), 1, 'secret'), '', 'emails');
        Queue::push(new Jobs\JobWithArguments('a', 1, 'secret'));
        Queue::push(new Jobs\BasicJob);

        $sizes = resolve(PayloadSizeRepository::class)->sizes();
        $bytes = strlen(Redis::connection('default')->lrange('queues:emails', 0, -1)[0]);

        $this->assertSame([1, 0], array_column($sizes['jobs'], 'large'));
        $this->assertSame([['emails', 1], ['default', 0]], array_map(fn ($queue) => [$queue['queue'], $queue['large']], $sizes['queues']));
        $this->assertSame([
            ['id' => $large, 'job' => Jobs\JobWithArguments::class, 'connection' => 'redis', 'queue' => 'emails', 'bytes' => $bytes, 'at' => static::NOW],
        ], resolve(PayloadSizeRepository::class)->largePayloads(static::NOW - 60));
    }

    public function test_large_payloads_are_listed_newest_first_for_the_trends_retention()
    {
        config(['horizon.payloads.warn_bytes' => 2000, 'horizon.trends' => ['interval' => 15, 'retention' => 1]]);

        $first = Queue::push(new Jobs\JobWithArguments(str_repeat('a', 3000), 1, 'secret'));

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::NOW + 1800));
        $second = Queue::push(new Jobs\JobWithArguments(str_repeat('a', 3000), 1, 'secret'));

        $repository = resolve(PayloadSizeRepository::class);

        $this->assertSame([$second, $first], array_column($repository->largePayloads(0), 'id'));
        $this->assertSame([$second], array_column($repository->largePayloads(static::NOW + 1), 'id'));
        $this->assertSame([$second], array_column($repository->largePayloads(0, 1), 'id'));

        // A large payload pushed after the retention period and an interval forgets the ones before it...
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::NOW + 4600));
        $third = Queue::push(new Jobs\JobWithArguments(str_repeat('a', 3000), 1, 'secret'));

        $this->assertSame([$third, $second], array_column($repository->largePayloads(0), 'id'));
    }

    public function test_no_payload_is_large_when_the_warning_size_is_zero()
    {
        config(['horizon.payloads.warn_bytes' => 0]);

        Queue::push(new Jobs\JobWithArguments(str_repeat('a', 3000), 1, 'secret'));

        $this->assertSame(0, resolve(PayloadSizeRepository::class)->sizes()['jobs'][0]['large']);
        $this->assertSame([], resolve(PayloadSizeRepository::class)->largePayloads(0));
    }

    public function test_delayed_front_of_queue_and_raw_pushes_are_recorded()
    {
        Queue::later(30, new Jobs\BasicJob);
        Queue::push(new Jobs\FrontOfQueueJob(5));
        Queue::pushRaw(json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Raw', 'job' => 'x', 'data' => []]), 'raw');

        $delayed = strlen(Redis::connection('default')->zrange('queues:default:delayed', 0, -1)[0]);
        $front = strlen(Redis::connection('default')->lrange('queues:default', 0, -1)[0]);
        $raw = strlen(Redis::connection('default')->lrange('queues:raw', 0, -1)[0]);

        $jobs = collect(resolve(PayloadSizeRepository::class)->sizes()['jobs'])->keyBy('name');

        $this->assertSame($delayed, $jobs[Jobs\BasicJob::class]['max']);
        $this->assertSame($front, $jobs[Jobs\FrontOfQueueJob::class]['max']);
        $this->assertSame($raw, $jobs['App\Jobs\Raw']['max']);
    }

    public function test_sizes_older_than_the_trend_retention_are_left_out()
    {
        config(['horizon.trends' => ['interval' => 15, 'retention' => 1]]);

        Queue::push(new Jobs\BasicJob);

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::NOW + 3600));
        Queue::push(new Jobs\JobWithArguments('a', 1, 'secret'));

        $this->assertSame([Jobs\JobWithArguments::class], array_column(resolve(PayloadSizeRepository::class)->sizes()['jobs'], 'name'));
    }

    public function test_the_largest_size_ever_recorded_outlives_the_trends_window()
    {
        config(['horizon.trends' => ['interval' => 15, 'retention' => 1]]);

        Queue::push(new Jobs\JobWithArguments(str_repeat('a', 3000), 1, 'secret'));
        $largest = strlen(Redis::connection('default')->lrange('queues:default', 0, -1)[0]);

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(static::NOW + 7200));
        Queue::push(new Jobs\JobWithArguments('a', 1, 'secret'));
        $recent = strlen(Redis::connection('default')->lrange('queues:default', 0, -1)[1]);

        $job = resolve(PayloadSizeRepository::class)->sizes()['jobs'][0];

        $this->assertSame([1, $recent, $largest], [$job['count'], $job['max'], $job['lifetime_max']]);
    }

    public function test_only_the_sampled_share_of_payloads_is_recorded()
    {
        config(['horizon.payloads.sample_rate' => 0.5]);

        Lottery::forceResultWithSequence([true, false, false, true]);

        foreach (range(1, 4) as $index) {
            Queue::push(new Jobs\BasicJob);
        }

        $this->assertSame(2, resolve(PayloadSizeRepository::class)->sizes()['jobs'][0]['count']);
    }

    public function test_a_sample_rate_of_zero_records_nothing()
    {
        config(['horizon.payloads.sample_rate' => 0]);

        Lottery::alwaysWin();

        Queue::push(new Jobs\BasicJob);

        $this->assertSame([], resolve(PayloadSizeRepository::class)->sizes()['jobs']);
    }

    public function test_nothing_is_recorded_when_disabled()
    {
        config(['horizon.payloads.enabled' => false]);

        Queue::push(new Jobs\BasicJob);

        $this->assertSame(['jobs' => [], 'queues' => []], resolve(PayloadSizeRepository::class)->sizes());
        $this->assertSame([], Redis::connection('horizon')->keys('payloads:*'));
    }
}
