<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;

class ReservedJobsControllerTest extends ControllerTest
{
    public function test_reserved_jobs_are_listed_with_their_total()
    {
        $this->reserve(1, 'default', 'App\Jobs\SendEmail');
        $this->reserve(2, 'emails', 'App\Jobs\SendEmail');
        resolve(JobRepository::class)->pushed('redis', 'default', $this->payload(3, 'App\Jobs\SendEmail'));

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/reserved');

        $response->assertOk();
        $this->assertSame(['1', '2'], array_column($response->json('jobs'), 'id'));
        $this->assertSame('reserved', $response->json('jobs.0.status'));
        $this->assertSame('App\Jobs\SendEmail', $response->json('jobs.0.payload.displayName'));
        $this->assertSame(2, $response->json('total'));
    }

    public function test_reserved_jobs_can_be_filtered_by_queue_and_name()
    {
        $this->reserve(1, 'default', 'App\Jobs\SendEmail');
        $this->reserve(2, 'emails', 'App\Jobs\SendEmail');
        $this->reserve(3, 'emails', 'App\Jobs\ProcessPodcast');

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/reserved?queue=emails&name=sendemail');

        $this->assertSame(['2'], array_column($response->json('jobs'), 'id'));
        $this->assertNull($response->json('total'));
    }

    public function test_jobs_their_queue_no_longer_holds_as_reserved_are_marked_as_stale()
    {
        $live = Queue::push(new BasicJob);
        Queue::connection('redis')->pop('default');

        // Only Horizon recorded this reservation, as when its worker died and the reservation was put back...
        $this->reserve(2, 'default', 'App\Jobs\SendEmail');

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/reserved');

        $response->assertOk();
        $this->assertSame([$live => false, '2' => true], array_column($response->json('jobs'), 'stale', 'id'));
        $this->assertSame(2, $response->json('total'));
        $this->assertNotNull(Redis::connection('horizon')->zscore('reserved_jobs', '2'));
    }

    public function test_the_jobs_of_a_queue_are_marked_as_stale()
    {
        $live = Queue::push(new BasicJob, '', 'emails');
        Queue::connection('redis')->pop('emails');

        $this->reserve(2, 'emails', 'App\Jobs\SendEmail');
        $this->reserve(3, 'default', 'App\Jobs\SendEmail');

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/reserved?queue=emails');

        $this->assertSame([$live => false, '2' => true], array_column($response->json('jobs'), 'stale', 'id'));
    }

    public function test_jobs_reserved_for_longer_than_their_connection_allows_are_marked_as_stale()
    {
        Queue::push(new BasicJob);
        Queue::connection('redis')->pop('default');

        $this->travel(10)->minutes();

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/reserved');

        $this->assertTrue($response->json('jobs.0.stale'));
    }

    public function test_stale_jobs_can_be_cleared()
    {
        $live = Queue::push(new BasicJob);
        Queue::connection('redis')->pop('default');

        $this->reserve(2, 'default', 'App\Jobs\SendEmail');

        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/jobs/reserved/stale')
            ->assertOk()
            ->assertExactJson(['cleared' => 1]);

        $this->assertSame([$live], array_column(
            $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/reserved')->json('jobs'), 'id'
        ));
        $this->assertSame('pending', Redis::connection('horizon')->hget('2', 'status'));
        $this->assertSame('reserved', Redis::connection('horizon')->hget($live, 'status'));
    }

    /**
     * Store a reserved job.
     *
     * @param  int  $id
     * @param  string  $queue
     * @param  string  $name
     * @return void
     */
    protected function reserve($id, $queue, $name)
    {
        $jobs = resolve(JobRepository::class);

        $jobs->pushed('redis', $queue, $this->payload($id, $name));
        $jobs->reserved('redis', $queue, $this->payload($id, $name));
    }

    /**
     * Create a job payload.
     *
     * @param  int  $id
     * @param  string  $name
     * @return \Laravel\Horizon\JobPayload
     */
    protected function payload($id, $name)
    {
        return new JobPayload(json_encode(['id' => $id, 'displayName' => $name, 'attempts' => 1]));
    }
}
