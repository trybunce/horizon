<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\RecordsPushedQueues;
use Laravel\Horizon\Events\MasterSupervisorOutOfMemory;
use Laravel\Horizon\Events\SupervisorOutOfMemory;
use Laravel\Horizon\Events\UnableToLaunchProcess;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Supervisor;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\WorkerProcess;
use Mockery;

class ProcessChecksTest extends AlertTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'horizon.env' => 'production',
            'horizon.defaults' => [],
            'horizon.environments' => [
                'production' => [
                    'supervisor-1' => ['connection' => 'redis', 'queue' => ['default', 'email'], 'maxProcesses' => 1, 'timeout' => 60],
                    'supervisor-2' => ['connection' => 'redis', 'queue' => ['reports'], 'maxProcesses' => 1, 'timeout' => 120],
                ],
            ],
            'queue.connections.redis.retry_after' => 90,
        ]);
    }

    public function test_misconfiguration_reports_a_supervisor_timeout_not_below_retry_after_at_once_and_once_a_day()
    {
        $this->onlyCheck('misconfiguration');

        $this->runChecks();

        $this->assertSame(['misconfiguration:timeout:supervisor-2'], $this->keysOf('misconfiguration'));
        $this->assertSame(['firing'], $this->notifier->sentFor('misconfiguration:timeout:supervisor-2'));

        $this->travel(86399)->seconds();
        $this->runChecks();
        $this->assertSame(['firing'], $this->notifier->sentFor('misconfiguration:timeout:supervisor-2'));

        $this->travel(1)->seconds();
        $this->runChecks();
        $this->assertSame(['firing', 'repeat'], $this->notifier->sentFor('misconfiguration:timeout:supervisor-2'));
    }

    public function test_misconfiguration_can_be_turned_off()
    {
        $this->onlyCheck('misconfiguration', ['enabled' => false]);

        $this->runChecks();

        $this->assertSame([], $this->keysOf('misconfiguration'));
    }

    public function test_unserved_queue_fires_when_jobs_wait_on_a_queue_no_supervisor_serves_and_suggests_a_close_name()
    {
        $this->onlyCheck('unserved_queue', ['for' => 0]);

        Queue::push(new BasicJob, '', 'emails');
        Queue::push(new BasicJob, '', 'default');

        $this->runChecks();

        $this->assertSame(['unserved_queue:redis:emails'], $this->keysOf('unserved_queue'));

        $alert = $this->states()['unserved_queue:redis:emails']->alert;
        $this->assertSame(1, $alert->context['waiting']);
        $this->assertSame('email', $alert->context['suggestion']);
        $this->assertStringContainsString('Did you mean [email]?', $alert->summary);
    }

    public function test_unserved_queue_waits_for_its_for_window_and_counts_delayed_jobs()
    {
        $this->onlyCheck('unserved_queue');

        Queue::later(600, new BasicJob, '', 'thumbnails');

        $this->runChecks();
        $this->travel(299)->seconds();
        $this->runChecks();
        $this->assertSame([], $this->notifier->sent);

        $this->travel(1)->seconds();
        $this->runChecks();
        $this->assertSame(['firing'], $this->notifier->sentFor('unserved_queue:redis:thumbnails'));
        $this->assertArrayNotHasKey('suggestion', $this->states()['unserved_queue:redis:thumbnails']->alert->context);
    }

    public function test_unserved_queue_ignores_queues_by_name_or_connection_with_wildcards()
    {
        $this->onlyCheck('unserved_queue', ['for' => 0, 'ignore' => ['tmp-*', 'redis:sync']]);

        Queue::push(new BasicJob, '', 'tmp-123');
        Queue::push(new BasicJob, '', 'sync');

        $this->runChecks();

        $this->assertSame([], $this->keysOf('unserved_queue'));
    }

    public function test_pushed_queues_are_only_recorded_while_the_check_is_enabled()
    {
        $this->onlyCheck('unserved_queue', ['enabled' => false]);
        config(['horizon.alerts.checks.memory_restarts.enabled' => false]);

        Queue::push(new BasicJob, '', 'emails');

        $this->assertSame([], app(JobRepository::class)->pushedQueues(0));

        config(['horizon.alerts.checks.unserved_queue.enabled' => true]);

        Queue::push(new BasicJob, '', 'emails');

        $this->assertSame(['redis:emails' => [BasicJob::class]], app(JobRepository::class)->pushedQueues(0));
    }

    public function test_unserved_queue_is_not_running_with_a_job_repository_that_does_not_record_pushed_queues()
    {
        $this->onlyCheck('unserved_queue', ['for' => 0]);

        $this->app->instance(JobRepository::class, Mockery::mock(JobRepository::class));

        $this->runChecks();

        $this->assertStringContainsString(
            class_basename(RecordsPushedQueues::class), app(AlertRepository::class)->checkStatuses()['unserved_queue']['unavailable']
        );
    }

    public function test_supervisor_out_of_memory_fires_at_once_and_recovers_after_its_window()
    {
        $this->onlyCheck('supervisor_out_of_memory');

        $supervisor = Mockery::mock(Supervisor::class);
        $supervisor->name = 'master-1:supervisor-1';
        $supervisor->options = new SupervisorOptions('master-1:supervisor-1', 'redis', 'default', memory: 128);

        event((new SupervisorOutOfMemory($supervisor))->setMemoryUsage(140.5));

        $this->runChecks();

        $alert = $this->states()['supervisor_out_of_memory:master-1:supervisor-1']->alert;
        $this->assertSame('warning', $alert->severity);
        $this->assertSame(141, $alert->context['memory']);
        $this->assertSame(['firing'], $this->notifier->sentFor($alert->key));

        $this->travel(601)->seconds();
        $this->runChecks();
        $this->assertSame(['firing', 'resolved'], $this->notifier->sentFor($alert->key));
    }

    public function test_master_out_of_memory_fires_at_once_as_critical()
    {
        $this->onlyCheck('master_out_of_memory');

        $master = Mockery::mock(MasterSupervisor::class);
        $master->name = 'master-1';
        $master->shouldReceive('memoryUsage')->andReturn(70.2);

        event(new MasterSupervisorOutOfMemory($master));

        $this->runChecks();

        $this->assertSame('critical', $this->states()['master_out_of_memory:master-1']->alert->severity);
        $this->assertSame(['firing'], $this->notifier->sentFor('master_out_of_memory:master-1'));
    }

    public function test_process_launch_failed_fires_at_once_and_can_be_turned_off()
    {
        $this->onlyCheck('process_launch_failed');

        $process = new WorkerProcess(Mockery::mock(), new SupervisorOptions('master-1:supervisor-1', 'redis', 'default'));

        event(new UnableToLaunchProcess($process));
        event(new UnableToLaunchProcess($process));

        $this->runChecks();

        $this->assertSame(2, $this->states()['process_launch_failed:master-1:supervisor-1']->alert->context['failures']);
        $this->assertSame('critical', $this->states()['process_launch_failed:master-1:supervisor-1']->alert->severity);

        $this->onlyCheck('process_launch_failed', ['enabled' => false]);
        $this->runChecks();

        $this->assertSame([], $this->keysOf('process_launch_failed'));
    }

    public function test_events_are_not_recorded_while_alerts_are_off()
    {
        config(['horizon.alerts.enabled' => false]);

        $process = new WorkerProcess(Mockery::mock(), new SupervisorOptions('master-1:supervisor-1', 'redis', 'default'));

        event(new UnableToLaunchProcess($process));

        config(['horizon.alerts.enabled' => true]);
        $this->onlyCheck('process_launch_failed');
        $this->runChecks();

        $this->assertSame([], $this->keysOf('process_launch_failed'));
    }
}
