<?php

namespace Laravel\Horizon\Tests\Feature;

use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\Tests\IntegrationTest;

class SupervisorOptionsTest extends IntegrationTest
{
    public function test_default_queue_is_used_when_null_is_given()
    {
        $options = new SupervisorOptions('name', 'redis');
        $this->assertSame('default', $options->queue);
    }

    public function test_json_option_is_passed_to_workers()
    {
        $options = new SupervisorOptions('name', 'redis');
        $this->assertStringNotContainsString('--json', $options->toWorkerCommand());

        $options->json = true;
        $this->assertStringContainsString('--json', $options->toWorkerCommand());
        $this->assertStringContainsString('--json', $options->toSupervisorCommand());
    }

    public function test_queue_weights_are_passed_to_workers_and_supervisors()
    {
        $options = new SupervisorOptions('name', 'redis', 'high,default');
        $this->assertStringNotContainsString('--weights', $options->toWorkerCommand());
        $this->assertStringNotContainsString('--weights', $options->toSupervisorCommand());

        $options->queueWeights = ['high' => 3, 'default' => 2];
        $this->assertStringContainsString('--weights="high:3,default:2"', $options->toWorkerCommand());
        $this->assertStringContainsString('--weights="high:3,default:2"', $options->toSupervisorCommand());
    }

    public function test_queue_weights_survive_a_json_round_trip()
    {
        $options = new SupervisorOptions('name', 'redis', 'high,default');
        $options->queueWeights = ['high' => 3, 'default' => 2];

        $restored = SupervisorOptions::fromArray(json_decode($options->toJson(), true));

        $this->assertSame(['high' => 3, 'default' => 2], $restored->queueWeights);
    }
}
