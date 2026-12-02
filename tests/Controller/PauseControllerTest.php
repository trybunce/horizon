<?php

namespace Laravel\Horizon\Tests\Controller;

use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\MasterSupervisorCommands\ContinueWorking;
use Laravel\Horizon\MasterSupervisorCommands\Pause;
use Laravel\Horizon\Tests\ControllerTest;
use Mockery;

class PauseControllerTest extends ControllerTest
{
    public function test_pausing_queues_a_pause_command_for_every_running_master()
    {
        $this->runningMasters(['web-1-abcd', 'worker-2-efgh']);

        $this->actingAs(new Fakes\User)
            ->post('/horizon/api/pause')
            ->assertNoContent();

        $this->assertSame([Pause::class], $this->pendingCommandsFor('web-1-abcd'));
        $this->assertSame([Pause::class], $this->pendingCommandsFor('worker-2-efgh'));
    }

    public function test_resuming_queues_a_continue_command_for_every_running_master()
    {
        $this->runningMasters(['web-1-abcd', 'worker-2-efgh']);

        $this->actingAs(new Fakes\User)
            ->delete('/horizon/api/pause')
            ->assertNoContent();

        $this->assertSame([ContinueWorking::class], $this->pendingCommandsFor('web-1-abcd'));
        $this->assertSame([ContinueWorking::class], $this->pendingCommandsFor('worker-2-efgh'));
    }

    public function test_pausing_and_resuming_conflict_when_no_master_is_running()
    {
        $this->runningMasters([]);

        $this->actingAs(new Fakes\User)
            ->post('/horizon/api/pause')
            ->assertStatus(409)
            ->assertJson(['message' => 'No master supervisors are running.']);

        $this->actingAs(new Fakes\User)
            ->delete('/horizon/api/pause')
            ->assertStatus(409)
            ->assertJson(['message' => 'No master supervisors are running.']);
    }

    /**
     * Register the given master supervisor names as running.
     *
     * @param  array  $names
     * @return void
     */
    protected function runningMasters(array $names)
    {
        $masters = Mockery::mock(MasterSupervisorRepository::class);
        $masters->shouldReceive('names')->andReturn($names);

        $this->app->instance(MasterSupervisorRepository::class, $masters);
    }

    /**
     * Get the class names of the pending commands for the given master.
     *
     * @param  string  $name
     * @return array
     */
    protected function pendingCommandsFor($name)
    {
        return collect(app(HorizonCommandQueue::class)->pending(MasterSupervisor::commandQueueFor($name)))
            ->pluck('command')
            ->all();
    }
}
