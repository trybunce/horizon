<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobLogger;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\PhpBinary;
use Laravel\Horizon\ProcessInspector;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\Feature\Fakes\WorkerWithoutSignals;
use Laravel\Horizon\Tests\IntegrationTest;
use RuntimeException;
use Symfony\Component\Process\Process;

class OrphanedWorkerTest extends IntegrationTest
{
    use CapturesJobLogs;

    /**
     * The processes started by the test.
     *
     * @var array<int, \Symfony\Component\Process\Process>
     */
    protected $processes = [];

    /**
     * The process IDs of the workers that ran a job of the test.
     *
     * @var array<int, int>
     */
    protected $workers = [];

    protected function tearDown(): void
    {
        // Stop the parents first, as a supervisor starts a new worker for each one that is gone...
        foreach ($this->processes as $process) {
            $process->stop();
        }

        foreach ($this->workers as $pid) {
            posix_kill($pid, SIGKILL);
        }

        parent::tearDown();
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);
    }

    public function test_a_worker_ends_its_job_and_takes_no_new_one_once_its_supervisor_was_killed()
    {
        $running = Queue::push(new Jobs\SlowJob);
        $waiting = Queue::push(new Jobs\BasicJob);

        $supervisor = $this->start(new Process(
            [PHP_BINARY, 'artisan', 'horizon:supervisor', 'orphans', 'redis'], dirname(__DIR__)
        ));

        $worker = $this->workerOf($running);

        $supervisor->signal(SIGKILL);

        $this->wait(fn () => $this->assertSame('completed', $this->job($running)->status));
        $this->wait(fn () => $this->assertTrue(ProcessInspector::isGone($worker)));

        $this->assertSame('pending', $this->job($waiting)->status);
    }

    public function test_a_worker_takes_no_job_when_its_supervisor_was_killed_while_it_was_booting()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $worker = $this->start(new Process(
            [PHP_BINARY, 'artisan', 'horizon:work', 'redis', '--supervisor=orphans', '--sleep=0', '--max-time=10'], dirname(__DIR__),
            ['HORIZON_SUPERVISOR_PID' => $this->deadProcessId()]
        ));

        $this->assertSame(0, $worker->wait());
        $this->assertSame('pending', $this->job($id)->status);
    }

    public function test_a_worker_that_was_started_by_hand_goes_on_without_its_parent()
    {
        $shell = $this->start(Process::fromShellCommandline(
            PhpBinary::path().' artisan horizon:work redis --sleep=0 & wait', dirname(__DIR__)
        ));

        $worker = $this->workerOf(Queue::push(new Jobs\SlowJob));

        $shell->signal(SIGKILL);

        // The worker looks at its parent between these two jobs at the latest...
        for ($i = 0; $i < 2; $i++) {
            $id = Queue::push(new Jobs\BasicJob);

            $this->wait(fn () => $this->assertSame('completed', $this->job($id)->status));
            $this->assertSame($worker, (int) $this->job($id)->pid);
        }
    }

    public function test_an_idle_worker_stops_once_its_supervisor_is_gone()
    {
        $worker = $this->orphan();

        $this->assertSame(0, $this->runDaemon($worker));
        $this->assertTrue($worker->shouldQuit);
    }

    public function test_a_paused_worker_stops_once_its_supervisor_is_gone()
    {
        $worker = $this->orphan();
        $worker->paused = true;

        $this->assertSame(0, $this->runDaemon($worker));
        $this->assertTrue($worker->shouldQuit);
    }

    public function test_a_worker_goes_on_while_its_supervisor_is_there()
    {
        $ids = [Queue::push(new Jobs\BasicJob), Queue::push(new Jobs\BasicJob)];

        $worker = WorkerWithoutSignals::fromWorker($this->worker())->setSupervisor('supervisor-1', posix_getppid());

        $this->runDaemon($worker, ['stopWhenEmpty' => true]);

        $this->assertFalse($worker->shouldQuit);
        $this->assertSame(['completed', 'completed'], array_map(fn ($id) => $this->job($id)->status, $ids));
        $this->assertNull($this->recordFor('worker.supervisor_lost'));
    }

    public function test_a_worker_logs_that_it_stops_because_its_supervisor_is_gone()
    {
        $this->runDaemon($this->orphan($pid = $this->deadProcessId()));

        $record = $this->recordFor('worker.supervisor_lost');

        $this->assertSame('warning', $record['level']);
        $this->assertSame(
            "Supervisor [supervisor-1] (process {$pid}) is gone, so its worker (process ".getmypid().') stops',
            $record['message']
        );
        $this->assertSame([
            'event' => 'worker.supervisor_lost',
            'supervisor' => 'supervisor-1',
            'supervisor_pid' => $pid,
            'pid' => getmypid(),
            'host' => MasterSupervisor::basename(),
        ], $record['context']);
    }

    public function test_a_worker_that_was_already_told_to_stop_logs_nothing()
    {
        $worker = $this->orphan();
        $worker->shouldQuit = true;

        $this->assertSame(0, $this->runDaemon($worker));
        $this->assertNull($this->recordFor('worker.supervisor_lost'));
    }

    public function test_a_log_that_can_not_be_written_does_not_keep_a_worker_from_stopping()
    {
        $this->mock(JobLogger::class)->shouldReceive('log')->once()->andThrow(new RuntimeException('Broken pipe'));

        $this->assertSame(0, $this->runDaemon($this->orphan()));
    }

    /**
     * Start the given process with the Redis client of the test.
     *
     * @param  \Symfony\Component\Process\Process  $process
     * @return \Symfony\Component\Process\Process
     */
    protected function start(Process $process)
    {
        $process->start(null, ['REDIS_CLIENT' => config('database.redis.client')]);

        return $this->processes[] = $process;
    }

    /**
     * Wait until a worker runs the given job, and get the ID of its process.
     *
     * @param  string  $id
     * @return int
     */
    protected function workerOf($id)
    {
        return $this->workers[] = retry(100, function () use ($id) {
            $this->assertSame('reserved', $this->job($id)->status);

            return (int) $this->job($id)->pid;
        }, 100);
    }

    /**
     * Get a worker whose supervisor is gone.
     *
     * @param  int|null  $pid
     * @return \Laravel\Horizon\Tests\Feature\Fakes\WorkerWithoutSignals
     */
    protected function orphan($pid = null)
    {
        return WorkerWithoutSignals::fromWorker($this->worker())
            ->setSupervisor('supervisor-1', $pid ?? $this->deadProcessId());
    }

    /**
     * Run the daemon loop of the given worker, for a few seconds at most.
     *
     * @param  \Laravel\Horizon\Worker  $worker
     * @param  array  $options
     * @return int
     */
    protected function runDaemon($worker, array $options = [])
    {
        $workerOptions = $this->workerOptions();

        foreach ($options + ['maxTime' => 3] as $name => $value) {
            $workerOptions->{$name} = $value;
        }

        return $worker->daemon('redis', 'default', $workerOptions);
    }

    /**
     * Get the given job as Horizon stores it.
     *
     * @param  string  $id
     * @return object
     */
    protected function job($id)
    {
        return app(JobRepository::class)->getJobs([$id])->first();
    }
}
