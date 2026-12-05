<?php

namespace Laravel\Horizon\Tests\Feature\Mcp;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Mcp\HorizonServer;
use Laravel\Horizon\Mcp\Tools\ListFailureGroups;
use Laravel\Horizon\Tests\Feature\Jobs\DeclinedChargeJob;
use Laravel\Horizon\Tests\Feature\Jobs\FailingJob;

class FailureGroupToolsTest extends McpTestCase
{
    public function test_failure_groups_are_listed_with_counts_and_a_sample_message_but_no_payload()
    {
        $this->travelTo(CarbonImmutable::createFromTimestamp(1800000000));

        $declined = $this->failJob(new DeclinedChargeJob(1));
        $this->failJob(new DeclinedChargeJob(2));
        $this->travel(1)->minute();
        $failing = $this->failJob(new FailingJob);

        $fingerprint = Redis::connection('horizon')->hget($declined, 'fingerprint');

        $response = HorizonServer::tool(ListFailureGroups::class);
        $data = $response->data();

        $this->assertSame([Redis::connection('horizon')->hget($failing, 'fingerprint'), $fingerprint], array_column($data['groups'], 'fingerprint'));
        $this->assertSame([
            'fingerprint' => $fingerprint,
            'job' => DeclinedChargeJob::class,
            'exception' => 'RuntimeException',
            'sample_message' => 'Card for invoice 2 was declined',
            'queues' => ['default'],
            'count' => 2,
            'first_seen' => '2027-01-15T08:00:00+00:00',
            'last_seen' => '2027-01-15T08:00:00+00:00',
            'state' => 'open',
            'regressed' => false,
        ], collect($data['groups'][1])->except('frame')->all());
        $this->assertNull($data['next_cursor']);
        $this->assertStringNotContainsString('tok_live_secret', $response->text());
        $this->assertStringNotContainsString('payload', $response->text());
    }

    public function test_failure_groups_can_be_sorted_filtered_and_paged()
    {
        $declined = $this->failJob(new DeclinedChargeJob(1));
        $this->failJob(new DeclinedChargeJob(2));
        $failing = $this->failJob(new FailingJob);

        $declinedGroup = Redis::connection('horizon')->hget($declined, 'fingerprint');
        $failingGroup = Redis::connection('horizon')->hget($failing, 'fingerprint');

        app(FailureGroupRepository::class)->resolve($failingGroup);

        $this->assertSame([$declinedGroup, $failingGroup], array_column(HorizonServer::tool(ListFailureGroups::class, ['sort' => 'count'])->data()['groups'], 'fingerprint'));
        $this->assertSame([$failingGroup], array_column(HorizonServer::tool(ListFailureGroups::class, ['state' => 'resolved'])->data()['groups'], 'fingerprint'));
        $this->assertSame([$declinedGroup], array_column(HorizonServer::tool(ListFailureGroups::class, ['job' => 'Declined'])->data()['groups'], 'fingerprint'));

        $first = HorizonServer::tool(ListFailureGroups::class, ['sort' => 'count', 'limit' => 1])->data();

        $this->assertSame([$declinedGroup], array_column($first['groups'], 'fingerprint'));
        $this->assertSame(0, $first['next_cursor']);
        $this->assertSame([$failingGroup], array_column(HorizonServer::tool(ListFailureGroups::class, ['sort' => 'count', 'cursor' => 0])->data()['groups'], 'fingerprint'));

        HorizonServer::tool(ListFailureGroups::class, ['state' => 'closed'])->assertHasErrors();
    }

    public function test_an_error_is_returned_when_failure_groups_are_disabled()
    {
        config(['horizon.failure_groups.enabled' => false]);

        HorizonServer::tool(ListFailureGroups::class)->assertHasErrors(['Failure groups are disabled']);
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
}
