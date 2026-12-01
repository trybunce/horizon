<?php

namespace Laravel\Horizon\Tests\Controller;

use Exception;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\JobWithArguments;

class JobArgumentsControllerTest extends ControllerTest
{
    public function test_job_endpoints_return_decoded_arguments()
    {
        $id = Queue::push(new JobWithArguments('INV-1', 10, 'secret'));

        $expected = ['invoice' => 'INV-1', 'amount' => 10, 'password' => '[hidden]'];

        $this->actingAs(new Fakes\User)
            ->get('/horizon/api/jobs/'.$id)
            ->assertJsonPath('arguments', $expected);

        $this->actingAs(new Fakes\User)
            ->get('/horizon/api/jobs/pending')
            ->assertJsonPath('jobs.0.arguments', $expected);

        $repository = app(JobRepository::class);

        $repository->failed(
            new Exception('Failed'), 'redis', 'default',
            new JobPayload($repository->getJobs([$id])->first()->payload)
        );

        $this->actingAs(new Fakes\User)
            ->get('/horizon/api/jobs/failed/'.$id)
            ->assertJsonPath('arguments', $expected);

        $this->actingAs(new Fakes\User)
            ->get('/horizon/api/jobs/failed')
            ->assertJsonPath('jobs.0.arguments', $expected);
    }

    public function test_job_lists_can_be_searched_by_class_name_and_arguments()
    {
        $first = Queue::push(new JobWithArguments('INV-3', 3, 'secret'));
        Queue::push(new JobWithArguments('INV-30', 30, 'secret'));
        $second = Queue::push(new JobWithArguments('INV-3', 3, 'secret'));
        Queue::push(new BasicJob);
        $third = Queue::push(new JobWithArguments('INV-3', 3, 'secret'));

        $response = $this->actingAs(new Fakes\User)
            ->get('/horizon/api/jobs/pending?name='.urlencode('JobWithArguments amount: 3'));

        $response->assertJsonPath('total', 3);
        $this->assertSame([$third, $second, $first], array_column($response->json('jobs'), 'id'));
        $response->assertJsonPath('jobs.0.arguments.invoice', 'INV-3');

        $response = $this->actingAs(new Fakes\User)
            ->get('/horizon/api/jobs/pending?starting_at=1&name='.urlencode('JobWithArguments amount: 3'));

        $response->assertJsonPath('total', 3);
        $this->assertSame([$first], array_column($response->json('jobs'), 'id'));
        $response->assertJsonPath('jobs.0.index', 2);

        $repository = app(JobRepository::class);

        $repository->failed(
            new Exception('Failed'), 'redis', 'default',
            new JobPayload($repository->getJobs([$second])->first()->payload)
        );

        $response = $this->actingAs(new Fakes\User)
            ->get('/horizon/api/jobs/failed?name='.urlencode('invoice: "inv-3"'));

        $response->assertJsonPath('total', 1);
        $response->assertJsonPath('jobs.0.id', $second);
    }
}
