<?php

namespace Laravel\Horizon\Tests\Controller;

use Exception;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\FailingJob;

class JobListFiltersTest extends ControllerTest
{
    public function test_pending_jobs_can_be_filtered_by_name_and_queue()
    {
        $this->store(function ($jobs, $queue, $payload) {
            $jobs->pushed('redis', $queue, $payload);
        });

        $this->assertFiltered('pending');
    }

    public function test_completed_jobs_can_be_filtered_by_name_and_queue()
    {
        $this->store(function ($jobs, $queue, $payload) {
            $jobs->pushed('redis', $queue, $payload);
            $jobs->completed($payload);
        });

        $this->assertFiltered('completed');
    }

    public function test_silenced_jobs_can_be_filtered_by_name_and_queue()
    {
        $this->store(function ($jobs, $queue, $payload) {
            $jobs->pushed('redis', $queue, $payload);
            $jobs->completed($payload, false, true);
        });

        $this->assertFiltered('silenced');
    }

    public function test_failed_jobs_can_be_filtered_by_name_and_queue()
    {
        $this->store(function ($jobs, $queue, $payload) {
            $jobs->failed(new Exception('Failed'), 'redis', $queue, $payload);
        });

        $this->assertFiltered('failed');
    }

    public function test_the_failed_tag_filter_wins_over_the_name_filter()
    {
        Queue::push(new FailingJob);
        $this->work();

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/failed?tag=first&name=nothing-matches');

        $this->assertCount(1, $response->json('jobs'));
        $this->assertSame(1, $response->json('total'));
    }

    public function test_filtered_lists_continue_after_the_last_matching_job()
    {
        $jobs = resolve(JobRepository::class);

        for ($i = 1; $i <= 120; $i++) {
            $jobs->pushed('redis', 'default', new JobPayload(json_encode([
                'id' => $i, 'displayName' => $i % 2 ? 'App\Jobs\SendEmail' : 'App\Jobs\ProcessPodcast',
            ])));
        }

        $first = $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/pending?name=SendEmail');

        $this->assertCount(50, $first->json('jobs'));
        $this->assertSame('119', $first->json('jobs.0.id'));
        $this->assertSame('21', $first->json('jobs.49.id'));

        $second = $this->actingAs(new Fakes\User)->getJson(
            '/horizon/api/jobs/pending?name=SendEmail&starting_at='.$first->json('jobs.49.index')
        );

        $this->assertSame(['19', '17', '15', '13', '11', '9', '7', '5', '3', '1'], array_column($second->json('jobs'), 'id'));
    }

    /**
     * Store the fixture jobs using the given callback.
     *
     * @param  callable  $callback
     * @return void
     */
    protected function store(callable $callback)
    {
        $jobs = resolve(JobRepository::class);

        foreach ([[1, 'default', 'App\Jobs\SendEmail'], [2, 'emails', 'App\Jobs\SendEmail'], [3, 'emails', 'App\Jobs\ProcessPodcast']] as [$id, $queue, $name]) {
            $callback($jobs, $queue, new JobPayload(json_encode(['id' => $id, 'displayName' => $name])));
        }
    }

    /**
     * Assert the given list can be filtered by name and queue.
     *
     * @param  string  $type
     * @return void
     */
    protected function assertFiltered($type)
    {
        $byQueue = $this->actingAs(new Fakes\User)->getJson("/horizon/api/jobs/{$type}?queue=emails");
        $byName = $this->actingAs(new Fakes\User)->getJson("/horizon/api/jobs/{$type}?name=SENDEMAIL");
        $both = $this->actingAs(new Fakes\User)->getJson("/horizon/api/jobs/{$type}?queue=emails&name=sendemail");

        $this->assertSame(['3', '2'], array_column($byQueue->json('jobs'), 'id'));
        $this->assertNull($byQueue->json('total'));
        $this->assertSame(['2', '1'], array_column($byName->json('jobs'), 'id'));
        $this->assertSame(['2'], array_column($both->json('jobs'), 'id'));
        $this->assertIsArray($both->json('jobs.0.payload'));
    }
}
