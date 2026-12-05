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

    public function test_failure_groups_can_not_be_shown_or_changed_without_access_to_horizon()
    {
        $group = '/horizon/api/failure-groups/'.sha1('group');

        $this->actingAs(new Fakes\User)->getJson($group)->assertForbidden();
        $this->actingAs(new Fakes\User)->postJson($group.'/retry')->assertForbidden();
        $this->actingAs(new Fakes\User)->deleteJson($group)->assertForbidden();
        $this->actingAs(new Fakes\User)->postJson($group.'/resolve')->assertForbidden();
        $this->actingAs(new Fakes\User)->deleteJson($group.'/resolve')->assertForbidden();
    }

    public function test_failed_jobs_can_not_be_exported_without_access_to_horizon()
    {
        $this->actingAs(new Fakes\User)->get('/horizon/api/jobs/failed/export')->assertForbidden();
    }
}
