<?php

namespace Laravel\Horizon\Tests\Feature;

use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Exec;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\ProcessInspector;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;

class ProcessInspectorTest extends IntegrationTest
{
    public function test_finds_orphaned_process_ids()
    {
        $exec = Mockery::mock(Exec::class);
        $exec->shouldReceive('run')->with('pgrep -f [h]orizon')->andReturn([1, 2, 3, 4, 5, 6]);
        $exec->shouldReceive('run')->with('pgrep -f horizon:purge')->andReturn([]);
        $exec->shouldReceive('run')->with('pgrep -P 2')->andReturn([4]);
        $exec->shouldReceive('run')->with('pgrep -P 3')->andReturn([5]);
        $this->app->instance(Exec::class, $exec);

        $supervisors = Mockery::mock(SupervisorRepository::class);
        $supervisors->shouldReceive('all')->andReturn([
            [
                'pid' => 2,
            ],
            [
                'pid' => 3,
            ],
        ]);
        $this->app->instance(SupervisorRepository::class, $supervisors);

        $masters = Mockery::mock(MasterSupervisorRepository::class);
        $masters->shouldReceive('all')->andReturn([
            [
                'pid' => 6,
            ],
        ]);
        $this->app->instance(MasterSupervisorRepository::class, $masters);

        $inspector = resolve(ProcessInspector::class);

        $this->assertEquals([1], $inspector->orphaned());
    }

    public function test_tells_if_a_process_is_gone()
    {
        $this->assertTrue(ProcessInspector::isGone($this->deadProcessId()));
        $this->assertFalse(ProcessInspector::isGone(getmypid()));

        // A record without a process ID tells nothing...
        $this->assertFalse(ProcessInspector::isGone(0));
    }

    public function test_a_process_of_another_user_is_not_gone()
    {
        $process = collect((new Exec)->run('ps -A -o uid= -o pid='))
            ->map(fn ($line) => sscanf($line, '%d %d'))
            ->first(fn ($process) => $process[0] !== posix_geteuid() && $process[1] > 1);

        if (is_null($process) || posix_kill($process[1], 0)) {
            $this->markTestSkipped('There is no process that the current user may not signal.');
        }

        $this->assertFalse(ProcessInspector::isGone($process[1]));
    }

    public function test_finds_the_other_masters_that_run_on_this_machine()
    {
        $exec = Mockery::mock(Exec::class);
        $exec->shouldReceive('run')->with('pgrep -f [h]orizon')->andReturn(['11', '12', (string) getmypid()]);
        $exec->shouldReceive('run')->with('pgrep -f horizon:purge')->andReturn([]);
        $this->app->instance(Exec::class, $exec);

        $host = MasterSupervisor::basename();

        $masters = Mockery::mock(MasterSupervisorRepository::class);
        $masters->shouldReceive('all')->andReturn([
            (object) ['name' => "{$host}-aaaa", 'pid' => '11'],
            // This one crashed. Its process ID is free, or another program has it now...
            (object) ['name' => "{$host}-bbbb", 'pid' => '13'],
            (object) ['name' => "{$host}-cccc", 'pid' => (string) getmypid()],
            (object) ['name' => "{$host}0-dddd", 'pid' => '12'],
            (object) ['name' => "{$host}-2-eeee", 'pid' => '12'],
        ]);
        $this->app->instance(MasterSupervisorRepository::class, $masters);

        $this->assertSame(["{$host}-aaaa"], resolve(ProcessInspector::class)->otherMasters()->pluck('name')->all());
    }
}
