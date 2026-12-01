<?php

namespace Laravel\Horizon\Tests\Feature;

use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\MasterSupervisorCommands\ContinueWorking;
use Laravel\Horizon\MasterSupervisorCommands\Pause;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\SupervisorProcess;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;

class MasterSupervisorPauseCommandsTest extends IntegrationTest
{
    protected function setUp(): void
    {
        parent::setUp();

        // A master loop exits the process once its memory limit is passed, which the test suite may reach...
        config(['horizon.memory_limit' => '1G']);
    }

    public function test_master_pauses_and_continues_from_its_command_queue()
    {
        $master = new MasterSupervisor;
        $master->working = true;
        $master->supervisors[] = new SupervisorProcess(
            new SupervisorOptions(MasterSupervisor::name().':name', 'redis'), $process = Mockery::mock()
        );

        $process->shouldReceive('isStarted')->andReturn(true);
        $process->shouldReceive('isRunning')->andReturn(true);
        $process->shouldReceive('signal');

        resolve(HorizonCommandQueue::class)->push($master->commandQueue(), Pause::class);

        $master->loop();

        $this->assertFalse($master->working);
        $this->assertSame('paused', resolve(MasterSupervisorRepository::class)->find($master->name)->status);

        resolve(HorizonCommandQueue::class)->push($master->commandQueue(), ContinueWorking::class);

        $master->loop();

        $this->assertTrue($master->working);
        $this->assertSame('running', resolve(MasterSupervisorRepository::class)->find($master->name)->status);
    }
}
