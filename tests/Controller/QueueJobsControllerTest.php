<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\ConditionallyFailingJob;

class QueueJobsControllerTest extends ControllerTest
{
    public function test_jobs_waiting_on_a_queue_are_listed_in_processing_order()
    {
        $first = Queue::push(new BasicJob);
        Queue::push(new BasicJob, '', 'other');
        $second = Queue::push(new ConditionallyFailingJob);

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/queues/default');

        $response->assertOk();
        $this->assertSame([$first, $second], array_column($response->json('jobs'), 'id'));
        $this->assertSame(BasicJob::class, $response->json('jobs.0.payload.displayName'));
        $this->assertSame(2, $response->json('total'));

        $page = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/queues/default?connection=redis&starting_at=0');

        $this->assertSame([$second], array_column($page->json('jobs'), 'id'));
    }

    public function test_jobs_waiting_on_a_queue_can_be_filtered_by_name()
    {
        Queue::push(new BasicJob);
        $id = Queue::push(new ConditionallyFailingJob);

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/queues/default?name=conditionally');

        $this->assertSame([$id], array_column($response->json('jobs'), 'id'));
        $this->assertNull($response->json('total'));
    }

    public function test_the_connection_must_be_a_configured_redis_connection()
    {
        $this->actingAs(new Fakes\User)
            ->getJson('/horizon/api/jobs/queues/default?connection=sync')
            ->assertStatus(422);

        $this->actingAs(new Fakes\User)
            ->getJson('/horizon/api/jobs/queues/default?connection=missing')
            ->assertStatus(422);
    }

    public function test_internal_queue_keys_can_not_be_read()
    {
        $this->actingAs(new Fakes\User)
            ->getJson('/horizon/api/jobs/queues/default:delayed')
            ->assertStatus(422);
    }
}
