<?php

namespace Laravel\Horizon\Tests\Controller;

use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;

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
