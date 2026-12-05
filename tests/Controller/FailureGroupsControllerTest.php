<?php

namespace Laravel\Horizon\Tests\Controller;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\FailureFingerprint;
use Laravel\Horizon\Tests\ControllerTest;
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
        ], $response->json('groups.1'));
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

    public function test_the_api_is_not_found_when_failure_groups_are_disabled()
    {
        config(['horizon.failure_groups.enabled' => false]);

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups')->assertNotFound();
    }

    /**
     * Record a failure of the SendInvoice job with the given message.
     *
     * @param  string  $message
     * @param  string  $id
     * @param  string  $queue
     * @return \Laravel\Horizon\FailureFingerprint
     */
    protected function recordFailure($message, $id, $queue = 'default')
    {
        $fingerprint = new FailureFingerprint('App\Jobs\SendInvoice', RuntimeException::class, $message, 'app/Jobs/SendInvoice.php:12');

        app(FailureGroupRepository::class)->record($fingerprint, $id, $queue);

        return $fingerprint;
    }
}
