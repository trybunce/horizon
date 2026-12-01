<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\MasterSupervisorCommands\StopJob;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\SupervisorProcess;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;
use Symfony\Component\Process\Process;

class StopJobTest extends IntegrationTest
{
    /**
     * The processes started by the test.
     *
     * @var array
     */
    protected $processes = [];

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(0);
        }

        parent::tearDown();
    }

    public function test_the_master_kills_the_worker_process_running_the_job()
    {
        $worker = $this->startProcess();
        $id = $this->reserveJobOn($worker->getPid());

        resolve(StopJob::class)->process($this->masterSupervising(getmypid()), [
            'id' => $id, 'pid' => $worker->getPid(), 'host' => MasterSupervisor::basename(),
        ]);

        $this->wait(fn () => $this->assertFalse($worker->isRunning()));
    }

    public function test_the_master_only_kills_its_own_worker_processes()
    {
        $worker = $this->startProcess();
        $id = $this->reserveJobOn($worker->getPid());

        resolve(StopJob::class)->process($this->masterSupervising($this->startProcess()->getPid()), [
            'id' => $id, 'pid' => $worker->getPid(), 'host' => MasterSupervisor::basename(),
        ]);

        resolve(StopJob::class)->process($this->masterSupervising(getmypid()), [
            'id' => $id, 'pid' => $worker->getPid(), 'host' => 'another-host',
        ]);

        usleep(200 * 1000);

        $this->assertTrue($worker->isRunning());
    }

    public function test_the_master_does_not_kill_a_worker_that_moved_on_to_another_job()
    {
        $worker = $this->startProcess();
        $id = $this->reserveJobOn($worker->getPid());

        Redis::connection('horizon')->hset($id, 'status', 'completed');

        resolve(StopJob::class)->process($this->masterSupervising(getmypid()), [
            'id' => $id, 'pid' => $worker->getPid(), 'host' => MasterSupervisor::basename(),
        ]);

        usleep(200 * 1000);

        $this->assertTrue($worker->isRunning());
    }

    /**
     * Start a long running child process of the test process.
     *
     * @return \Symfony\Component\Process\Process
     */
    protected function startProcess()
    {
        $process = Process::fromShellCommandline('sleep 30');

        $process->start();

        return $this->processes[] = $process;
    }

    /**
     * Reserve a job as if the given process was running it.
     *
     * @param  int  $pid
     * @return string
     */
    protected function reserveJobOn($pid)
    {
        $id = Queue::push(new Jobs\BasicJob);

        Queue::connection('redis')->pop('default');

        Redis::connection('horizon')->hset($id, 'pid', $pid);

        return $id;
    }

    /**
     * Create a master supervisor with a single supervisor process with the given process ID.
     *
     * @param  int  $pid
     * @return \Laravel\Horizon\MasterSupervisor
     */
    protected function masterSupervising($pid)
    {
        $process = Mockery::mock(Process::class);
        $process->shouldReceive('getPid')->andReturn($pid);

        $master = new MasterSupervisor;

        $master->supervisors = collect([new SupervisorProcess(new SupervisorOptions('test:supervisor', 'redis'), $process)]);

        return $master;
    }
}
