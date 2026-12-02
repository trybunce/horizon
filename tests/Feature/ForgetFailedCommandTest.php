<?php

namespace Laravel\Horizon\Tests\Feature;

use Laravel\Horizon\Tests\IntegrationTest;

class ForgetFailedCommandTest extends IntegrationTest
{
    public function test_command_stops_when_no_job_id_is_given()
    {
        $this->artisan('horizon:forget')
            ->expectsOutputToContain('No failed job ID provided.')
            ->doesntExpectOutputToContain('No failed job matches the given ID.')
            ->assertExitCode(1);
    }
}
