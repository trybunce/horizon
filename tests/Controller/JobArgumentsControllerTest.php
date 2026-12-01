<?php

namespace Laravel\Horizon\Tests\Controller;

use Exception;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;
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
}
