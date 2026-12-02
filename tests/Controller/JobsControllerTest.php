<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\RetryingJob;

class JobsControllerTest extends ControllerTest
{
    public function test_job_includes_its_previous_attempts()
    {
        $id = Queue::push(new RetryingJob);
        $this->work();

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/jobs/'.$id);

        $response->assertOk();
        $response->assertJsonPath('previous_attempts.0.attempt', 1);
        $response->assertJsonPath('previous_attempts.0.type', 'exception');
    }

    public function test_job_without_previous_attempts_returns_an_empty_list()
    {
        $id = Queue::push(new RetryingJob);

        $this->actingAs(new Fakes\User)
            ->get('/horizon/api/jobs/'.$id)
            ->assertJsonPath('previous_attempts', []);
    }
}
