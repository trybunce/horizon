<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Lottery;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\IntegrationTest;

class LargePayloadLoggingTest extends IntegrationTest
{
    use CapturesJobLogs;

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);

        $app['config']->set('horizon.payloads.warn_bytes', 2048);
    }

    protected function tearDown(): void
    {
        Lottery::determineResultNormally();

        parent::tearDown();
    }

    public function test_a_payload_over_the_warning_size_is_logged_as_a_warning_with_its_size()
    {
        $id = Queue::push(new Jobs\JobWithArguments(str_repeat('a', 3000), 1, 'secret'), '', 'emails');
        Queue::push(new Jobs\BasicJob);

        $bytes = strlen(Redis::connection('default')->lrange('queues:emails', 0, -1)[0]);

        $records = collect($this->records())->where('event', 'job.payload_large')->values();

        $this->assertCount(1, $records);
        $this->assertSame('warning', $records[0]['level']);
        $this->assertSame("[job:{$id}] has a payload of ".round($bytes / 1024, 1).' KB, over the warning size of 2 KB', $records[0]['message']);
        $this->assertSame([
            'event' => 'job.payload_large',
            'job_id' => $id,
            'job' => Jobs\JobWithArguments::class,
            'connection' => 'redis',
            'queue' => 'emails',
            'bytes' => $bytes,
            'warn_bytes' => 2048,
        ], $records[0]['context']);
    }

    public function test_large_payloads_are_logged_even_when_their_size_is_not_sampled()
    {
        config(['horizon.payloads.sample_rate' => 0.5]);

        Lottery::alwaysLose();

        Queue::push(new Jobs\JobWithArguments(str_repeat('a', 3000), 1, 'secret'));

        $this->assertNotNull($this->recordFor('job.payload_large'));
    }

    public function test_nothing_is_logged_when_payload_sizes_are_off()
    {
        config(['horizon.payloads.enabled' => false]);

        Queue::push(new Jobs\JobWithArguments(str_repeat('a', 3000), 1, 'secret'));

        $this->assertNull($this->recordFor('job.payload_large'));
    }
}
