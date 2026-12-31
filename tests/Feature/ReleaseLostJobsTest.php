<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Locks\InsightRepository;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\LostJobReleaser;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Middleware\WithoutOverlapping;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\IntegrationTest;
use Symfony\Component\Process\Process;

class ReleaseLostJobsTest extends IntegrationTest
{
    use CapturesJobLogs;

    protected function setUp(): void
    {
        parent::setUp();

        InsightRepository::resumeWrites();

        // A master loop exits the process once its memory limit is passed, which the test suite may reach...
        config(['horizon.memory_limit' => '1G']);
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('queue.failed.driver', 'null');

        $this->captureJobLogs($app);
    }

    public function test_the_master_puts_a_job_whose_worker_died_back_on_its_queue_to_run_again()
    {
        $id = $this->reserveJobOn($this->deadProcessId());

        (new MasterSupervisor)->loop();

        $this->assertQueueHolds(ready: 1, reserved: 0);

        $job = $this->repository()->getJobs([$id])->first();

        $this->assertSame('pending', $job->status);
        $this->assertEmpty($job->pid);
        $this->assertSame(0, $this->repository()->countReserved());

        $this->workWithRetries();

        $this->assertSame('completed', $this->repository()->getJobs([$id])->first()->status);
        $this->assertQueueHolds(ready: 0, reserved: 0);
    }

    public function test_the_master_looks_for_lost_jobs_once_a_minute()
    {
        $master = new MasterSupervisor;
        $master->loop();

        $this->reserveJobOn($this->deadProcessId());

        $master->loop();
        $this->assertQueueHolds(ready: 0, reserved: 1);

        $this->travel(61)->seconds();

        $master->loop();
        $this->assertQueueHolds(ready: 1, reserved: 0);
    }

    public function test_lost_jobs_are_left_alone_when_turned_off()
    {
        config(['horizon.release_lost_jobs' => false]);

        $this->reserveJobOn($this->deadProcessId());

        $master = new MasterSupervisor;

        $master->loop();
        $this->assertQueueHolds(ready: 0, reserved: 1);

        config(['horizon.release_lost_jobs' => true]);

        $master->loop();
        $this->assertQueueHolds(ready: 1, reserved: 0);
    }

    public function test_lost_jobs_past_the_first_page_are_put_back_too()
    {
        $pid = $this->deadProcessId();

        for ($i = 0; $i < 51; $i++) {
            $this->reserveJobOn($pid);
        }

        $this->assertSame(51, resolve(LostJobReleaser::class)->release());
        $this->assertQueueHolds(ready: 51, reserved: 0);
    }

    public function test_a_lost_job_that_can_not_be_put_back_does_not_stop_the_others()
    {
        config(['queue.connections.broken' => ['driver' => 'redis', 'connection' => 'missing', 'queue' => 'default']]);

        foreach (['broken', 'redis', 'broken'] as $connection) {
            $id = $this->reserveJobOn($this->deadProcessId());

            Redis::connection('horizon')->hset($id, 'connection', $connection);
        }

        $this->assertSame(1, resolve(LostJobReleaser::class)->release());
        $this->assertQueueHolds(ready: 1, reserved: 2);
    }

    public function test_jobs_whose_worker_may_still_be_running_are_left_alone()
    {
        $this->reserveJobOn(getmypid());

        $elsewhere = $this->reserveJobOn($this->deadProcessId());
        Redis::connection('horizon')->hset($elsewhere, 'host', 'another-host');

        $unknown = $this->reserveJobOn($this->deadProcessId());
        Redis::connection('horizon')->hdel($unknown, 'pid');

        $this->assertSame(0, resolve(LostJobReleaser::class)->release());
        $this->assertQueueHolds(ready: 0, reserved: 3);
        $this->assertSame(3, $this->repository()->countReserved());
    }

    public function test_nothing_is_put_back_while_another_master_uses_the_same_host_name()
    {
        $this->reserveJobOn($this->deadProcessId());

        foreach (['aaaa', 'bbbb'] as $token) {
            $master = new MasterSupervisor;
            $master->name = MasterSupervisor::basename().'-'.$token;
            $master->persist();
        }

        $this->assertSame(0, resolve(LostJobReleaser::class)->release());

        resolve(MasterSupervisorRepository::class)->forget(MasterSupervisor::basename().'-bbbb');

        $this->assertSame(1, resolve(LostJobReleaser::class)->release());
    }

    public function test_a_job_its_worker_finished_before_it_died_is_not_put_back()
    {
        $this->reserveJobOn($this->deadProcessId());

        Redis::connection()->del(Queue::connection('redis')->redisKey('default').':reserved');

        $this->assertSame(0, resolve(LostJobReleaser::class)->release());
        $this->assertQueueHolds(ready: 0, reserved: 0);
    }

    public function test_a_job_another_worker_picked_up_meanwhile_is_not_put_back()
    {
        Queue::push(new Jobs\BasicJob);

        $queue = Queue::connection('redis');
        $lost = $queue->pop('default')->getReservedJob();

        // The reservation runs out, so the next worker gets the job...
        $this->travel(5)->minutes();
        $current = $queue->pop('default')->getReservedJob();

        $this->assertFalse($queue->releaseReserved('default', $lost));
        $this->assertQueueHolds(ready: 0, reserved: 1);

        $this->assertTrue($queue->releaseReserved('default', $current));
        $this->assertQueueHolds(ready: 1, reserved: 0);
    }

    public function test_a_job_without_a_limit_on_its_tries_is_failed_once_it_lost_three_workers()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $this->loseWorkers($id, 3);
        $this->workWithTries(0);

        $job = $this->repository()->getJobs([$id])->first();

        $this->assertSame('failed', $job->status);
        $this->assertStringContainsString(Jobs\BasicJob::class.' was not retried: 3 workers died while they ran it.', $job->exception);
        $this->assertQueueHolds(ready: 0, reserved: 0);
    }

    public function test_a_job_that_lost_too_many_workers_is_not_reported_as_processed()
    {
        $processed = false;

        Event::listen(JobProcessed::class, function () use (&$processed) {
            $processed = true;
        });

        $this->loseWorkers(Queue::push(new Jobs\BasicJob), 3);
        $this->workWithTries(0);

        $this->assertFalse($processed);
    }

    public function test_a_job_with_a_retry_window_is_failed_once_it_lost_three_workers()
    {
        $id = Queue::push(new Jobs\RetryWindowJob);

        $this->loseWorkers($id, 3);

        // Laravel ignores the tries of a job until its retry window has passed...
        $this->workWithTries(5);

        $this->assertSame('failed', $this->repository()->getJobs([$id])->first()->status);
    }

    public function test_a_job_with_tries_left_runs_again_after_three_lost_workers()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $this->loseWorkers($id, 3);
        $this->workWithTries(5);

        $this->assertSame('completed', $this->repository()->getJobs([$id])->first()->status);
    }

    public function test_only_the_attempts_that_lost_their_worker_count_toward_the_limit()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $this->loseWorkers($id, 2);
        $this->releaseTimes(2);
        $this->workWithTries(0);

        $this->assertSame('completed', $this->repository()->getJobs([$id])->first()->status);
    }

    public function test_attempts_that_timed_out_do_not_count_toward_the_limit()
    {
        $id = Queue::push(new Jobs\RetryWindowJob(3600));

        $this->loseWorkers($id, 3, timedOut: true);
        $this->workWithTries(0);

        $this->assertSame('completed', $this->repository()->getJobs([$id])->first()->status);
    }

    public function test_a_failed_job_that_is_pushed_again_starts_without_lost_workers()
    {
        $id = Queue::push(new Jobs\BasicJob);
        $payload = $this->repository()->getJobs([$id])->first()->payload;

        $this->loseWorkers($id, 3);
        $this->workWithTries(0);

        $this->assertSame('failed', $this->repository()->getJobs([$id])->first()->status);

        // The "queue:retry" command pushes a job again with the same ID...
        $this->assertSame($id, Queue::connection('redis')->pushRaw($payload));

        $this->releaseTimes(3);
        $this->workWithTries(0);

        $this->assertSame('completed', $this->repository()->getJobs([$id])->first()->status);
    }

    public function test_a_stopped_job_is_failed_once_its_worker_is_gone()
    {
        $id = $this->reserveJobOn($this->deadProcessId());

        $this->repository()->markAsStopped($id);

        resolve(LostJobReleaser::class)->release();

        $this->work();

        $job = $this->repository()->getJobs([$id])->first();

        $this->assertSame('failed', $job->status);
        $this->assertStringContainsString('The job was stopped from the dashboard.', $job->exception);
        $this->assertQueueHolds(ready: 0, reserved: 0);
    }

    public function test_the_overlap_lock_of_a_lost_job_does_not_block_its_next_run()
    {
        Jobs\MiddlewareJob::$ran = 0;

        $job = new Jobs\MiddlewareJob('overlap_drop');
        $id = $this->reserveJobOn($this->deadProcessId(), $job);

        $this->holdOverlapLock($id, (new WithoutOverlapping('shared'))->getLockKey($job));
        $this->holdOverlapLock('another-job', 'another-lock');

        resolve(LostJobReleaser::class)->release();

        $this->workWithRetries();

        $this->assertSame(1, Jobs\MiddlewareJob::$ran);
        $this->assertFalse(Cache::lock('another-lock')->get());
    }

    public function test_a_lost_worker_is_logged_and_kept_as_a_previous_attempt()
    {
        $id = $this->reserveJobOn($pid = $this->deadProcessId());

        resolve(LostJobReleaser::class)->release();

        $record = $this->recordFor('job.worker_lost');

        $this->assertSame('warning', $record['level']);
        $this->assertSame($id, $record['context']['job_id']);
        $this->assertSame($pid, $record['context']['pid']);
        $this->assertSame(1, $record['context']['attempt']);

        $attempts = json_decode(Redis::connection('horizon')->hget($id, 'previous_attempts'), true);

        $this->assertCount(1, $attempts);
        $this->assertSame(1, $attempts[0]['attempt']);
        $this->assertSame('worker_lost', $attempts[0]['type']);
        $this->assertStringContainsString("process {$pid}", $attempts[0]['message']);
    }

    public function test_an_attempt_that_timed_out_keeps_the_timeout_as_its_cause()
    {
        $id = Queue::push(new Jobs\BasicJob);

        event(new JobTimedOut('redis', Queue::connection('redis')->pop('default'), 60));

        // A worker kills itself after a job timed out...
        Redis::connection('horizon')->hset($id, 'pid', $this->deadProcessId());

        $this->assertSame(1, resolve(LostJobReleaser::class)->release());

        $attempts = json_decode(Redis::connection('horizon')->hget($id, 'previous_attempts'), true);

        $this->assertSame(['timeout'], array_column($attempts, 'type'));
    }

    /**
     * Reserve a job as if the given process was running it.
     *
     * @param  int  $pid
     * @param  object|null  $job
     * @return string
     */
    protected function reserveJobOn($pid, $job = null)
    {
        $id = Queue::push($job ?? new Jobs\BasicJob);

        Queue::connection('redis')->pop('default');

        Redis::connection('horizon')->hset($id, 'pid', $pid);

        return $id;
    }

    /**
     * Let the worker of the given job die the given number of times.
     *
     * @param  string  $id
     * @param  int  $times
     * @param  bool  $timedOut
     * @return void
     */
    protected function loseWorkers($id, $times, $timedOut = false)
    {
        for ($i = 0; $i < $times; $i++) {
            $job = Queue::connection('redis')->pop('default');

            if ($timedOut) {
                event(new JobTimedOut('redis', $job, 60));
            }

            Redis::connection('horizon')->hset($id, 'pid', $this->deadProcessId());

            $this->assertSame(1, resolve(LostJobReleaser::class)->release());
        }
    }

    /**
     * Let the next job release itself the given number of times.
     *
     * @param  int  $times
     * @return void
     */
    protected function releaseTimes($times)
    {
        for ($i = 0; $i < $times; $i++) {
            Queue::connection('redis')->pop('default')->release();
        }
    }

    /**
     * Get the ID of a process that has already ended.
     *
     * @return int
     */
    protected function deadProcessId()
    {
        $process = new Process(['sleep', '10']);

        $process->start();

        $pid = $process->getPid();

        $process->stop();

        return $pid;
    }

    /**
     * Take an overlap lock the way the overlap middleware does when the given job starts.
     *
     * @param  string  $id
     * @param  string  $key
     * @return void
     */
    protected function holdOverlapLock($id, $key)
    {
        Cache::lock($key, 0, 'owner')->get();

        app(LockIndex::class)->put([
            'kind' => 'overlap', 'key' => $key, 'owner' => 'owner', 'job_id' => $id, 'held_since' => time(), 'expires_at' => null,
        ]);
    }

    /**
     * Run the next job with tries left.
     *
     * @return void
     */
    protected function workWithRetries()
    {
        $this->worker()->runNextJob('redis', 'default', tap($this->workerOptions(), function ($options) {
            $options->maxTries = 3;
        }));
    }

    /**
     * Run the next job on a Horizon worker with the given number of tries.
     *
     * @param  int  $tries
     * @return void
     */
    protected function workWithTries($tries)
    {
        $this->artisan('horizon:work', [
            'connection' => 'redis', '--queue' => 'default', '--once' => true, '--tries' => $tries,
        ])->run();
    }

    /**
     * Assert that the default queue holds the given number of ready and reserved jobs.
     *
     * @param  int  $ready
     * @param  int  $reserved
     * @return void
     */
    protected function assertQueueHolds($ready, $reserved)
    {
        $key = Queue::connection('redis')->redisKey('default');

        $this->assertSame($ready, Redis::connection()->llen($key));
        $this->assertSame($reserved, Redis::connection()->zcard($key.':reserved'));
    }

    /**
     * Get the job repository.
     *
     * @return \Laravel\Horizon\Repositories\RedisJobRepository
     */
    protected function repository()
    {
        return $this->app->make(JobRepository::class);
    }
}
