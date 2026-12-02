<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Alerts\Fleet;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Events\LongWaitDetected;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Notifications\LongWaitDetected as LongWaitDetectedNotification;
use Laravel\Horizon\Tests\InteractsWithQueuePausing;

class QueueChecksTest extends AlertTestCase
{
    use InteractsWithQueuePausing;

    public function test_horizon_down_only_runs_from_the_check_command_and_waits_for_its_for_window()
    {
        $this->onlyCheck('horizon_down');
        $this->runningMasters([]);

        $this->runChecks();
        $this->assertSame([], $this->keysOf('horizon_down'));

        $this->runChecks(outsideFleet: true);
        $this->assertSame('pending', $this->states()['horizon_down:fleet']->status());

        $this->travel(120)->seconds();
        $this->runChecks(outsideFleet: true);
        $this->assertSame(['firing'], $this->notifier->sentFor('horizon_down:fleet'));
        $this->assertSame('critical', $this->states()['horizon_down:fleet']->alert->severity);
    }

    public function test_horizon_down_is_quiet_while_a_master_reports_in_or_when_turned_off()
    {
        $this->onlyCheck('horizon_down', ['for' => 0]);
        $this->runningMasters(['master-1' => 'running']);

        $this->runChecks(outsideFleet: true);
        $this->assertSame([], $this->keysOf('horizon_down'));

        $this->onlyCheck('horizon_down', ['enabled' => false, 'for' => 0]);
        $this->runningMasters([]);

        $this->runChecks(outsideFleet: true);
        $this->assertSame([], $this->keysOf('horizon_down'));
    }

    public function test_queue_wait_fires_when_the_oldest_job_waited_longer_than_the_threshold()
    {
        $this->onlyCheck('queue_wait', ['for' => 0]);
        $this->workPools(['redis:default' => 1, 'redis:low' => 1]);
        $this->ready('default', 1, Carbon::now()->getTimestamp() - 61);
        $this->ready('low', 1, Carbon::now()->getTimestamp() - 30);

        $this->runChecks();

        $this->assertSame(['queue_wait:redis:default'], $this->keysOf('queue_wait'));
        $this->assertSame(61, $this->states()['queue_wait:redis:default']->alert->context['wait']);
        $this->assertSame(60, $this->states()['queue_wait:redis:default']->alert->context['threshold']);
    }

    public function test_queue_wait_waits_for_its_for_window()
    {
        $this->onlyCheck('queue_wait');
        $this->workPools(['redis:default' => 1]);
        $this->ready('default', 1, Carbon::now()->getTimestamp() - 100);

        $this->runChecks();
        $this->travel(59)->seconds();
        $this->runChecks();
        $this->assertSame([], $this->notifier->sent);

        $this->travel(1)->seconds();
        $this->runChecks();
        $this->assertSame(['firing'], $this->notifier->sentFor('queue_wait:redis:default'));
    }

    public function test_queue_wait_reads_the_waits_by_pool_key_like_long_wait_detected()
    {
        $this->onlyCheck('queue_wait', ['for' => 0]);
        $this->workPools(['redis:high,default' => 1]);
        $this->ready('default', 1, Carbon::now()->getTimestamp() - 20);

        config(['horizon.waits' => ['redis:default' => 10]]);
        $this->runChecks();
        $this->assertSame([], $this->keysOf('queue_wait'));

        config(['horizon.waits' => ['redis:high,default' => 10]]);
        $this->runChecks();
        $this->assertSame(['queue_wait:redis:default'], $this->keysOf('queue_wait'));
    }

    public function test_only_an_integer_zero_turns_a_pool_off_and_fractions_are_kept()
    {
        $this->onlyCheck('queue_wait', ['for' => 0]);
        $this->workPools(['redis:default' => 1]);
        $this->ready('default', 1, Carbon::now()->getTimestamp() - 1);

        config(['horizon.waits' => ['redis:default' => 0]]);
        $this->runChecks();
        $this->assertSame([], $this->keysOf('queue_wait'));

        config(['horizon.waits' => ['redis:default' => '0']]);
        $this->runChecks();
        $this->assertSame(['queue_wait:redis:default'], $this->keysOf('queue_wait'));

        app(AlertRepository::class)->forget('queue_wait:redis:default');

        config(['horizon.waits' => ['redis:default' => 0.5]]);
        $this->runChecks();
        $this->assertSame(0.5, $this->states()['queue_wait:redis:default']->alert->context['threshold']);
    }

    public function test_queue_wait_overrides_win_over_waits_and_a_queue_entry_beats_its_pool()
    {
        $this->workPools(['redis:high,default' => 1]);
        $this->ready('default', 1, Carbon::now()->getTimestamp() - 20);

        config(['horizon.waits' => ['redis:high,default' => 10]]);

        $this->onlyCheck('queue_wait', ['for' => 0, 'queues' => ['high,default' => 30]]);
        $this->runChecks();
        $this->assertSame([], $this->keysOf('queue_wait'), 'The pool override wins over the waits.');

        $this->onlyCheck('queue_wait', ['for' => 0, 'queues' => ['high,default' => 30, 'redis:default' => 15]]);
        $this->runChecks();
        $this->assertSame(15, $this->states()['queue_wait:redis:default']->alert->context['threshold'], 'The queue entry beats its pool.');

        $this->onlyCheck('queue_wait', ['for' => 0, 'queues' => ['default' => 0]]);
        $this->runChecks();
        $this->assertSame([], $this->keysOf('queue_wait'), 'An override of 0 turns the queue off.');
    }

    public function test_queue_wait_takes_the_lowest_threshold_of_the_pools_a_queue_is_in()
    {
        $this->workPools(['redis:high,default' => 1, 'redis:default,low' => 1]);
        $this->ready('default', 1, Carbon::now()->getTimestamp() - 20);

        $this->onlyCheck('queue_wait', ['for' => 0, 'queues' => ['redis:high,default' => 0, 'default,low' => 120]]);
        config(['horizon.waits' => ['redis:high,default' => 15]]);
        $this->runChecks();
        $this->assertSame([], $this->keysOf('queue_wait'));

        $this->onlyCheck('queue_wait', ['for' => 0, 'queues' => ['redis:high,default' => 15, 'default,low' => 120]]);
        $this->runChecks();
        $this->assertSame(15, $this->states()['queue_wait:redis:default']->alert->context['threshold']);
    }

    public function test_long_wait_notifications_stand_down_for_the_pools_queue_wait_covers()
    {
        Notification::fake();
        Horizon::routeMailNotificationsTo('taylor@laravel.com');

        $this->onlyCheck('queue_wait');

        event(new LongWaitDetected('redis', 'default', 120));
        Notification::assertNothingSent();

        config(['horizon.alerts.checks.queue_wait.queues' => ['default' => 0]]);
        event(new LongWaitDetected('redis', 'default', 120));
        Notification::assertSentOnDemandTimes(LongWaitDetectedNotification::class, 1);
    }

    public function test_long_wait_notifications_are_sent_when_queue_wait_or_alerts_are_off()
    {
        Notification::fake();
        Horizon::routeMailNotificationsTo('taylor@laravel.com');

        $this->onlyCheck('queue_wait', ['enabled' => false]);
        event(new LongWaitDetected('redis', 'default', 120));

        config(['horizon.alerts.enabled' => false, 'horizon.alerts.checks.queue_wait.enabled' => true]);
        event(new LongWaitDetected('redis', 'low', 120));

        Notification::assertSentOnDemandTimes(LongWaitDetectedNotification::class, 2);
    }

    public function test_queue_stalled_fires_when_jobs_wait_workers_are_assigned_and_nothing_finishes()
    {
        $this->onlyCheck('queue_stalled', ['for' => 0]);
        $this->workPools(['redis:default' => 2]);
        $this->ready('default', 3);
        app(MetricsRepository::class)->incrementQueue('default', 10);

        $this->runChecks();
        $this->assertSame([], $this->keysOf('queue_stalled'), 'Nothing to compare with yet.');

        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['queue_stalled:redis:default'], $this->keysOf('queue_stalled'));
        $this->assertSame(3, $this->states()['queue_stalled:redis:default']->alert->context['waiting']);
    }

    public function test_queue_stalled_is_quiet_while_jobs_finish_or_nobody_works_the_queue()
    {
        $this->onlyCheck('queue_stalled', ['for' => 0]);
        $this->workPools(['redis:default' => 2, 'redis:idle' => 0]);
        $this->ready('default', 3);
        $this->ready('idle', 3);

        $this->runChecks();
        app(MetricsRepository::class)->incrementQueue('default', 10);
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame([], $this->keysOf('queue_stalled'));
    }

    public function test_queue_stalled_waits_for_its_for_window_and_can_be_turned_off()
    {
        $this->onlyCheck('queue_stalled');
        $this->workPools(['redis:default' => 2]);
        $this->ready('default', 3);

        foreach (range(1, 6) as $run) {
            $this->runChecks();
            $this->travel(60)->seconds();
        }

        $this->assertSame([], $this->notifier->sent);

        $this->runChecks();
        $this->assertSame(['firing'], $this->notifier->sentFor('queue_stalled:redis:default'));

        $this->onlyCheck('queue_stalled', ['enabled' => false]);
        $this->runChecks();
        $this->assertSame([], $this->keysOf('queue_stalled'));
    }

    public function test_queue_not_draining_fires_when_the_backlog_grew_and_the_time_to_clear_passed_the_threshold()
    {
        $this->onlyCheck('queue_not_draining', ['for' => 0, 'threshold' => 15, 'window' => 600]);
        $this->workPools(['redis:default' => 1]);
        app(MetricsRepository::class)->incrementQueue('default', 1000);
        $this->ready('default', 10);

        $this->runChecks();
        $this->travel(300)->seconds();
        $this->ready('default', 10);
        $this->runChecks();
        $this->assertSame([], $this->keysOf('queue_not_draining'), 'The window is not full yet.');

        $this->travel(300)->seconds();
        $this->runChecks();

        $this->assertSame(['queue_not_draining:redis:default'], $this->keysOf('queue_not_draining'));
        $this->assertSame(20, $this->states()['queue_not_draining:redis:default']->alert->context['backlog']);
    }

    public function test_queue_not_draining_is_quiet_when_the_backlog_shrank_or_an_override_raises_or_turns_off_the_threshold()
    {
        $this->workPools(['redis:default' => 1]);
        app(MetricsRepository::class)->incrementQueue('default', 1000);
        $this->ready('default', 30);

        foreach ([['queues' => []], ['queues' => ['default' => 60]], ['queues' => ['redis:default' => 0]]] as $index => $settings) {
            $this->onlyCheck('queue_not_draining', ['for' => 0, 'threshold' => 15, 'window' => 600] + $settings);

            $this->runChecks();
            $this->travel(600)->seconds();

            if ($index === 0) {
                Redis::connection('default')->lpop('queues:default');
            } else {
                $this->ready('default', 10);
            }

            $this->runChecks();
            $this->travel(600)->seconds();

            $this->assertSame([], $this->keysOf('queue_not_draining'));
        }
    }

    public function test_queue_paused_fires_for_a_paused_supervisor_once_its_for_window_passed()
    {
        $this->onlyCheck('queue_paused');
        $this->runningMasters(['master-1' => 'running']);
        $this->workPools(['redis:default' => 1], 'paused');

        $this->runChecks();
        $this->travel(899)->seconds();
        $this->runChecks();
        $this->assertSame([], $this->notifier->sent);

        $this->travel(1)->seconds();
        $this->runChecks();
        $this->assertSame(['firing'], $this->notifier->sentFor('queue_paused:supervisor:master-1:supervisor-1'));
    }

    public function test_queue_paused_reports_a_paused_master_instead_of_its_supervisors()
    {
        $this->onlyCheck('queue_paused', ['for' => 0]);
        $this->runningMasters(['master-1' => 'paused']);
        $this->workPools(['redis:default' => 1], 'paused');

        $this->runChecks();

        $this->assertSame(['queue_paused:master:master-1'], $this->keysOf('queue_paused'));
    }

    public function test_queue_paused_reports_a_paused_queue_and_can_be_turned_off()
    {
        $this->useRedisCacheForQueuePausing();

        $this->onlyCheck('queue_paused', ['for' => 0]);
        $this->runningMasters(['master-1' => 'running']);
        $this->workPools(['redis:default' => 1, 'redis:emails' => 1]);

        $this->app['queue']->pause('redis', 'emails');

        $this->runChecks();
        $this->assertSame(['queue_paused:queue:redis:emails'], $this->keysOf('queue_paused'));
        $this->assertTrue(app(Fleet::class)->queuePaused('redis', 'emails'));

        $this->onlyCheck('queue_paused', ['enabled' => false]);
        $this->runChecks();
        $this->assertSame([], $this->keysOf('queue_paused'));
    }

    public function test_failure_rate_counts_the_failures_of_each_queue_in_the_window()
    {
        $this->onlyCheck('failure_rate', ['threshold' => 3, 'window' => 300]);

        $this->runChecks();
        $this->failJobs('App\Jobs\Import', 'default', 3);
        $this->failJobs('App\Jobs\Import', 'low', 2);
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['failure_rate:queue:default'], $this->keysOf('failure_rate'));
        $this->assertSame(3, $this->states()['failure_rate:queue:default']->alert->context['failed']);

        $this->travel(301)->seconds();
        $this->runChecks();
        $this->assertSame([], $this->keysOf('failure_rate'), 'The failures left the window.');
    }

    public function test_failure_rate_can_count_per_job_with_overrides()
    {
        $this->onlyCheck('failure_rate', ['threshold' => 3, 'per' => 'job', 'jobs' => ['App\Jobs\Flaky' => 0, 'App\Jobs\Payment' => 1]]);

        $this->runChecks();
        $this->failJobs('App\Jobs\Flaky', 'default', 5);
        $this->failJobs('App\Jobs\Payment', 'default', 1);
        $this->failJobs('App\Jobs\Import', 'default', 2);
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['failure_rate:job:App\Jobs\Payment'], $this->keysOf('failure_rate'));
    }

    public function test_failure_rate_in_percent_needs_enough_jobs()
    {
        $this->onlyCheck('failure_rate', ['mode' => 'percent', 'threshold' => 50, 'min_jobs' => 4, 'queues' => ['low' => 0]]);

        $this->runChecks();
        $this->failJobs('App\Jobs\Import', 'default', 2);
        app(MetricsRepository::class)->incrementQueue('default', 10);
        $this->failJobs('App\Jobs\Import', 'emails', 2);
        $this->failJobs('App\Jobs\Import', 'low', 9);
        foreach (range(1, 3) as $job) {
            app(MetricsRepository::class)->incrementQueue('low', 10);
        }
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame([], $this->keysOf('failure_rate'), 'Too few jobs on default and emails, and low is off.');

        $this->failJobs('App\Jobs\Import', 'default', 1);
        $this->travel(60)->seconds();
        $this->runChecks();

        $this->assertSame(['failure_rate:queue:default'], $this->keysOf('failure_rate'));
        $this->assertEquals(75, $this->states()['failure_rate:queue:default']->alert->context['percent']);
    }

    /**
     * Record failed jobs in the metrics.
     *
     * @param  string  $job
     * @param  string  $queue
     * @param  int  $times
     * @return void
     */
    protected function failJobs($job, $queue, $times)
    {
        foreach (range(1, $times) as $time) {
            app(MetricsRepository::class)->incrementCounter($job, $queue, 'failed');
        }
    }
}
