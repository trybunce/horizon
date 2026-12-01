<?php

namespace Laravel\Horizon\Tests\Feature\Mcp;

use Exception;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Mcp\HorizonServer;
use Laravel\Horizon\Mcp\Tools\GetJob;
use Laravel\Horizon\Mcp\Tools\ListJobs;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\ChargeCustomer;

class JobToolsTest extends McpTestCase
{
    public function test_list_jobs_returns_small_summaries_with_masked_arguments()
    {
        $first = Queue::push(new ChargeCustomer('INV-1', 'tok_live_123'));
        $second = Queue::pushOn('billing', new ChargeCustomer('INV-2', 'tok_live_456'));
        $basic = Queue::push(new BasicJob);

        $response = HorizonServer::tool(ListJobs::class, ['status' => 'pending']);

        $response->assertOk();

        $data = $response->data();

        $this->assertSame([$basic, $second, $first], array_column($data['jobs'], 'id'));
        $this->assertSame(['invoice' => 'INV-2', 'apiToken' => '[hidden]'], $data['jobs'][1]['arguments']);
        $this->assertSame('billing', $data['jobs'][1]['queue']);
        $this->assertSame(ChargeCustomer::class, $data['jobs'][1]['name']);
        $this->assertSame('pending', $data['jobs'][1]['status']);
        $this->assertNull($data['next_cursor']);
        $this->assertArrayNotHasKey('payload', $data['jobs'][1]);
        $this->assertStringNotContainsString('tok_live', $response->text());
    }

    public function test_list_jobs_can_be_filtered_by_search_queue_and_tag_and_paged_by_cursor()
    {
        $first = Queue::push(new ChargeCustomer('INV-1', 'secret'));
        $second = Queue::pushOn('billing', new ChargeCustomer('INV-2', 'secret'));
        $third = Queue::push(new ChargeCustomer('INV-3', 'secret'));
        Queue::push(new BasicJob);

        $this->assertSame([$second], $this->ids(['status' => 'pending', 'search' => 'invoice: INV-2']));
        $this->assertSame([$second], $this->ids(['status' => 'pending', 'queue' => 'billing']));
        $this->assertSame([$first], $this->ids(['status' => 'pending', 'tag' => 'invoice:INV-1']));

        $page = HorizonServer::tool(ListJobs::class, ['status' => 'pending', 'search' => 'ChargeCustomer', 'limit' => 2])->data();

        $this->assertSame([$third, $second], array_column($page['jobs'], 'id'));
        $this->assertNotNull($page['next_cursor']);

        $this->assertSame([$first], $this->ids([
            'status' => 'pending', 'search' => 'ChargeCustomer', 'limit' => 2, 'cursor' => $page['next_cursor'],
        ]));
    }

    public function test_failed_jobs_are_listed_with_a_short_exception()
    {
        $id = Queue::push(new ChargeCustomer('INV-1', 'secret'));

        $this->markAsFailed($id, new Exception('Card declined'));

        $data = HorizonServer::tool(ListJobs::class, ['status' => 'failed'])->data();

        $this->assertSame([$id], array_column($data['jobs'], 'id'));
        $this->assertStringStartsWith('Exception: Card declined', $data['jobs'][0]['exception']);
        $this->assertStringNotContainsString('Stack trace', $data['jobs'][0]['exception']);
    }

    public function test_get_job_returns_the_details_of_a_job_without_its_payload()
    {
        config(['horizon.mcp.exception_length' => 40]);

        $id = Queue::push(new ChargeCustomer('INV-1', 'tok_live_123'));

        $jobs = app(JobRepository::class);
        $payload = json_decode($jobs->getJobs([$id])->first()->payload, true);
        $payload['uniqueLock'] = ['owner' => 'lock-owner-secret', 'key' => 'lock-key'];

        $jobs->reserved('redis', 'default', new JobPayload(json_encode($payload)));
        $jobs->recordAttempt($id, ['attempt' => 1, 'type' => 'exception', 'class' => Exception::class, 'message' => 'Timeout', 'trace' => str_repeat('x', 100), 'at' => '1700000000.5'], 5);
        $this->markAsFailed($id, new Exception('Card declined'));
        $jobs->storeRetryReference($id, 'retry-1');

        $response = HorizonServer::tool(GetJob::class, ['id' => $id]);

        $response->assertOk();

        $job = $response->data();

        $this->assertSame($id, $job['id']);
        $this->assertSame('failed', $job['status']);
        $this->assertSame(['invoice' => 'INV-1', 'apiToken' => '[hidden]'], $job['arguments']);
        $this->assertSame(0, $job['attempts']);
        $this->assertSame(['tries' => 5, 'max_exceptions' => 2, 'timeout' => 30, 'backoff' => '10,60', 'retry_until' => null], $job['limits']);
        $this->assertSame(['billing', 'invoice:INV-1'], $job['tags']);
        $this->assertSame(getmypid(), (int) $job['worker']['pid']);
        $this->assertNotEmpty($job['worker']['host']);
        $this->assertNotNull($job['timings']['pushed_at']);
        $this->assertNotNull($job['timings']['failed_at']);
        $this->assertSame('Timeout', $job['previous_attempts'][0]['message']);
        $this->assertSame(43, mb_strlen($job['previous_attempts'][0]['trace']));
        $this->assertSame('retry-1', $job['retries'][0]['id']);
        $this->assertSame(43, mb_strlen($job['exception']));
        $this->assertStringStartsWith('Exception: Card declined', $job['exception']);
        $this->assertArrayNotHasKey('payload', $job);
        $this->assertArrayNotHasKey('context', $job);
        $this->assertStringNotContainsString('tok_live', $response->text());
        $this->assertStringNotContainsString('command', $response->text());
        $this->assertStringNotContainsString('lock-owner-secret', $response->text());

        $full = HorizonServer::tool(GetJob::class, ['id' => $id, 'full_exception' => true])->data();

        $this->assertStringContainsString('Stack trace', $full['exception']);
        $this->assertSame(100, strlen($full['previous_attempts'][0]['trace']));
    }

    public function test_get_job_reports_a_missing_job()
    {
        HorizonServer::tool(GetJob::class, ['id' => 'missing'])
            ->assertHasErrors(['Job [missing] was not found.']);
    }

    /**
     * Get the IDs of the jobs listed for the given arguments.
     *
     * @param  array  $arguments
     * @return array
     */
    protected function ids(array $arguments)
    {
        return array_column(HorizonServer::tool(ListJobs::class, $arguments)->data()['jobs'], 'id');
    }

    /**
     * Mark the job with the given ID as failed.
     *
     * @param  string  $id
     * @param  \Exception  $exception
     * @return void
     */
    protected function markAsFailed($id, Exception $exception)
    {
        $jobs = app(JobRepository::class);

        $jobs->failed($exception, 'redis', 'default', new JobPayload($jobs->getJobs([$id])->first()->payload));
    }
}
