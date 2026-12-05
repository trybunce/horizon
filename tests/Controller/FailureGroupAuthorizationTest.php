<?php

namespace Laravel\Horizon\Tests\Controller;

use Laravel\Horizon\Horizon;
use Laravel\Horizon\Tests\ControllerTest;

class FailureGroupAuthorizationTest extends ControllerTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Horizon::auth(fn () => false);
    }

    public function test_failure_groups_can_not_be_listed_without_access_to_horizon()
    {
        $this->actingAs(new Fakes\User)->getJson('/horizon/api/failure-groups')->assertForbidden();
    }
}
