<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\FailureFingerprint;
use RuntimeException;

class FailureGroupCheckTest extends AlertTestCase
{
    public function test_a_new_failure_group_fires_a_warning_until_the_window_passes()
    {
        $this->onlyCheck('failure_group_new');

        $fingerprint = $this->recordFailure('App\Jobs\SendInvoice', 'Card of ada@example.com declined');
        $this->recordFailure('App\Jobs\SendInvoice', 'Card of grace@example.com declined');

        $this->runChecks();

        $key = 'failure_group_new:'.$fingerprint->hash;

        $this->assertSame([$key], $this->keysOf('failure_group_new'));
        $this->assertSame(['firing'], $this->notifier->sentFor($key));

        $alert = $this->states()[$key]->alert;

        $this->assertSame('warning', $alert->severity);
        $this->assertSame('New failure of SendInvoice: RuntimeException', $alert->title);
        $this->assertSame('[App\Jobs\SendInvoice] started failing with RuntimeException in the last 600s, 2 time(s) so far on [default]: Card of {email} declined', $alert->summary);
        $this->assertSame(['fingerprint' => $fingerprint->hash, 'job' => 'App\Jobs\SendInvoice', 'exception' => RuntimeException::class, 'message' => 'Card of {email} declined', 'count' => 2, 'queues' => ['default'], 'regressed' => false], $alert->context);
        $this->assertStringEndsWith('/horizon/failed/groups/'.$fingerprint->hash, $alert->url);

        $this->travel(601)->seconds();
        $this->recordFailure('App\Jobs\SendInvoice', 'Card of ada@example.com declined');
        $this->runChecks();

        $this->assertSame([], $this->keysOf('failure_group_new'));
        $this->assertSame(['firing', 'resolved'], $this->notifier->sentFor($key));
    }

    public function test_a_resolved_group_that_fails_again_fires()
    {
        $fingerprint = $this->recordFailure('App\Jobs\SendInvoice', 'Card declined');
        app(FailureGroupRepository::class)->resolve($fingerprint->hash);
        $this->travel(1)->hour();

        $this->onlyCheck('failure_group_new');
        $this->runChecks();

        $this->assertSame([], $this->keysOf('failure_group_new'));

        $this->recordFailure('App\Jobs\SendInvoice', 'Card declined');
        $this->runChecks();

        $alert = $this->states()['failure_group_new:'.$fingerprint->hash]->alert;

        $this->assertSame('Resolved failure of SendInvoice is back: RuntimeException', $alert->title);
        $this->assertTrue($alert->context['regressed']);
    }

    public function test_ignored_jobs_and_groups_seen_again_after_the_window_do_not_fire()
    {
        $this->recordFailure('App\Jobs\Refund', 'Old failure');
        $this->travel(601)->seconds();
        $this->recordFailure('App\Jobs\Refund', 'Old failure');
        $this->recordFailure('App\Jobs\NoisyJob', 'Noise');

        $this->onlyCheck('failure_group_new', ['ignore' => ['App\Jobs\NoisyJob']]);
        $this->runChecks();

        $this->assertSame([], $this->keysOf('failure_group_new'));
    }

    public function test_the_check_follows_the_engine_rules_for_how_long_and_severity()
    {
        $this->onlyCheck('failure_group_new', ['for' => 120, 'severity' => 'critical']);

        $fingerprint = $this->recordFailure('App\Jobs\SendInvoice', 'Card declined');
        $this->runChecks();

        $this->assertSame([], $this->notifier->sentFor('failure_group_new:'.$fingerprint->hash));

        $this->travel(120)->seconds();
        $this->runChecks();

        $this->assertSame(['firing'], $this->notifier->sentFor('failure_group_new:'.$fingerprint->hash));
        $this->assertSame('critical', $this->states()['failure_group_new:'.$fingerprint->hash]->alert->severity);
    }

    public function test_the_check_is_unavailable_when_failure_groups_are_disabled()
    {
        config(['horizon.failure_groups.enabled' => false]);
        $this->onlyCheck('failure_group_new');

        $this->runChecks();

        $this->assertStringContainsString('horizon.failure_groups.enabled', app(AlertRepository::class)->checkStatuses()['failure_group_new']['unavailable']);
    }

    /**
     * Record a failure of the given job with the given message.
     *
     * @param  string  $job
     * @param  string  $message
     * @return \Laravel\Horizon\FailureFingerprint
     */
    protected function recordFailure($job, $message)
    {
        $fingerprint = new FailureFingerprint($job, RuntimeException::class, $message, 'app/Jobs/Job.php:12');

        app(FailureGroupRepository::class)->record($fingerprint, uniqid('job-'), 'default');

        return $fingerprint;
    }
}
