<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\JobWithArguments;

class PayloadSizesControllerTest extends ControllerTest
{
    public function test_the_payload_sizes_are_reported_per_job_class_and_queue()
    {
        config(['horizon.payloads.warn_bytes' => 2000]);

        Queue::push(new BasicJob);
        $large = Queue::push(new JobWithArguments(str_repeat('a', 3000), 1, 'secret'), '', 'emails');

        $bytes = strlen(Redis::connection('default')->lrange('queues:emails', 0, -1)[0]);

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/payloads')->assertOk();

        $response->assertJsonPath('enabled', true);
        $response->assertJsonPath('warn_bytes', 2000);
        $response->assertJsonPath('sample_rate', 1);
        $response->assertJsonPath('window', ['retention_hours' => 24, 'interval_minutes' => 15]);
        $response->assertJsonPath('classes', ['≤ 1 KB', '≤ 10 KB', '≤ 100 KB', '≤ 1 MB', '> 1 MB']);
        $response->assertJsonPath('jobs.0.name', JobWithArguments::class);
        $response->assertJsonPath('jobs.0.max', $bytes);
        $response->assertJsonPath('jobs.0.large', 1);
        $response->assertJsonPath('jobs.0.histogram', [0, 1, 0, 0, 0]);
        $response->assertJsonPath('jobs.1.name', BasicJob::class);
        $response->assertJsonPath('queues.0.queue', 'emails');
        $response->assertJsonPath('queues.1.queue', 'default');
        $response->assertJsonPath('large.0.id', $large);
        $response->assertJsonPath('large.0.bytes', $bytes);
        $this->assertCount(1, $response->json('large'));
    }

    public function test_nothing_is_reported_when_disabled()
    {
        Queue::push(new BasicJob);

        config(['horizon.payloads.enabled' => false]);

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/payloads')
            ->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('jobs', [])
            ->assertJsonPath('queues', [])
            ->assertJsonPath('large', []);
    }

    public function test_the_report_needs_horizon_access()
    {
        Horizon::auth(fn () => false);

        $this->getJson('/horizon/api/payloads')->assertForbidden();
    }
}
