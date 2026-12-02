<?php

namespace Laravel\Horizon\Tests\Controller;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Contracts\TrendRepository;
use Laravel\Horizon\Tests\ControllerTest;

class TrendsControllerTest extends ControllerTest
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_trends_are_returned_per_queue_in_aligned_buckets()
    {
        config(['horizon.trends' => ['interval' => 60, 'retention' => 3]]);

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1700000000));
        resolve(TrendRepository::class)->recordFailure('emails');

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/trends');

        $response->assertOk();
        $response->assertExactJson([
            'labels' => [1699992000, 1699995600, 1699999200],
            'workload' => ['emails' => [null, null, null]],
            'wait' => ['emails' => [null, null, null]],
            'failures' => ['emails' => [null, null, 1]],
        ]);
    }

    public function test_trends_without_queues_are_empty_objects()
    {
        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/trends');

        $response->assertOk();
        $this->assertCount(96, $response->json('labels'));
        $this->assertStringContainsString('"workload":{}', $response->getContent());
        $this->assertStringContainsString('"failures":{}', $response->getContent());
    }
}
