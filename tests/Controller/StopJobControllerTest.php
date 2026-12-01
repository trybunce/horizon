<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\MasterSupervisorCommands\StopJob;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;

class StopJobControllerTest extends ControllerTest
{
    public function test_stopping_a_running_job_asks_the_master_on_its_host_to_stop_the_worker()
    {
        $id = Queue::push(new BasicJob);

        Queue::connection('redis')->pop('default');

        $this->registerMaster($local = MasterSupervisor::basename().'-abcd');
        $this->registerMaster($remote = 'another-host-efgh');

        $this->actingAs(new Fakes\User)->post('/horizon/api/jobs/stop/'.$id)->assertStatus(202);

        $commands = resolve(HorizonCommandQueue::class)->pending(MasterSupervisor::commandQueueFor($local));

        $this->assertCount(1, $commands);
        $this->assertSame(StopJob::class, $commands[0]->command);
        $this->assertSame(['id' => $id, 'pid' => getmypid(), 'host' => MasterSupervisor::basename()], $commands[0]->options);
        $this->assertSame([], resolve(HorizonCommandQueue::class)->pending(MasterSupervisor::commandQueueFor($remote)));
        $this->assertTrue(resolve(JobRepository::class)->wasStopped($id));
    }

    public function test_only_running_jobs_can_be_stopped()
    {
        $id = Queue::push(new BasicJob);

        $this->registerMaster(MasterSupervisor::basename().'-abcd');

        $this->actingAs(new Fakes\User)->postJson('/horizon/api/jobs/stop/'.$id)->assertStatus(422);

        $this->assertSame([], resolve(HorizonCommandQueue::class)->pending(MasterSupervisor::commandQueueFor(MasterSupervisor::basename().'-abcd')));
        $this->assertFalse(resolve(JobRepository::class)->wasStopped($id));
    }

    public function test_unknown_jobs_can_not_be_stopped()
    {
        $this->actingAs(new Fakes\User)->postJson('/horizon/api/jobs/stop/missing')->assertNotFound();
    }

    /**
     * Register a running master supervisor with the given name.
     *
     * @param  string  $name
     * @return void
     */
    protected function registerMaster($name)
    {
        $master = new MasterSupervisor;
        $master->name = $name;

        resolve(MasterSupervisorRepository::class)->update($master);
    }
}
