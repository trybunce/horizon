<?php

namespace Laravel\Horizon\Tests\Controller;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;

class DelayedJobsControllerTest extends ControllerTest
{
    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::now());

        $jobs = resolve(JobRepository::class);

        $scheduled = new JobPayload(json_encode(['id' => 1, 'displayName' => 'App\Jobs\SendEmail', 'attempts' => 0]));
        $jobs->pushed('redis', 'default', $scheduled);
        $jobs->delayed('redis', 'default', $scheduled, 120);

        $retry = new JobPayload(json_encode(['id' => 2, 'displayName' => 'App\Jobs\ProcessPodcast', 'attempts' => 1]));
        $jobs->pushed('redis', 'emails', $retry);
        $jobs->reserved('redis', 'emails', $retry);
        $jobs->released('redis', 'emails', $retry, 30);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_all_delayed_jobs_are_listed_soonest_first()
    {
        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/delayed?filter=both');

        $response->assertOk();
        $this->assertSame(['2', '1'], array_column($response->json('jobs'), 'id'));
        $this->assertSame(CarbonImmutable::now()->getTimestamp() + 30, $response->json('jobs.0.available_at'));
        $this->assertSame(CarbonImmutable::now()->getTimestamp() + 120, $response->json('jobs.1.available_at'));
        $this->assertSame('App\Jobs\ProcessPodcast', $response->json('jobs.0.payload.displayName'));
        $this->assertSame(2, $response->json('total'));
    }

    public function test_delayed_jobs_can_be_filtered_by_scheduled_or_retry()
    {
        $scheduled = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/delayed?filter=scheduled');
        $retries = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/delayed?filter=retry');

        $this->assertSame(['1'], array_column($scheduled->json('jobs'), 'id'));
        $this->assertSame('scheduled', $scheduled->json('jobs.0.delay_type'));
        $this->assertNull($scheduled->json('total'));
        $this->assertSame(['2'], array_column($retries->json('jobs'), 'id'));
        $this->assertSame('retry', $retries->json('jobs.0.delay_type'));
    }

    public function test_delayed_jobs_can_be_filtered_by_queue_and_name()
    {
        $byQueue = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/delayed?queue=emails');
        $byName = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/delayed?name=sendemail');

        $this->assertSame(['2'], array_column($byQueue->json('jobs'), 'id'));
        $this->assertNull($byQueue->json('total'));
        $this->assertSame(['1'], array_column($byName->json('jobs'), 'id'));
    }
}
