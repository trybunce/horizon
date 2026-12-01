<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Horizon\Alerts\AlertManager;
use Laravel\Horizon\Alerts\AlertNotifier;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeCheck;
use Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeNotifier;
use Laravel\Horizon\Tests\IntegrationTest;
use Mockery;

abstract class AlertTestCase extends IntegrationTest
{
    /**
     * The fake notifier.
     *
     * @var \Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeNotifier
     */
    protected $notifier;

    protected function setUp(): void
    {
        parent::setUp();

        FakeCheck::reset();
        $this->resetNotificationRoutes();

        config(['horizon.alerts.enabled' => true]);

        $this->freezeSecond();
    }

    protected function tearDown(): void
    {
        Horizon::$alertChecks = [];

        FakeCheck::reset();
        $this->resetNotificationRoutes();

        parent::tearDown();
    }

    /**
     * Forget the notification routes given to Horizon.
     *
     * @return void
     */
    protected function resetNotificationRoutes()
    {
        Horizon::$email = Horizon::$slackWebhookUrl = Horizon::$slackChannel = Horizon::$smsNumber = null;
    }

    /**
     * Run only the fake check, recording notifications instead of sending them.
     *
     * @param  array  $settings
     * @return void
     */
    protected function onlyFakeCheck(array $settings = [])
    {
        Horizon::alertCheck(FakeCheck::class);

        foreach (AlertManager::$checks as $check) {
            config(['horizon.alerts.checks.'.app($check)->slug().'.enabled' => false]);
        }

        config(['horizon.alerts.checks.fake' => $settings]);

        $this->fakeNotifier();
    }

    /**
     * Run only the given built-in check with the given settings, recording notifications instead of sending them.
     *
     * @param  string  $slug
     * @param  array  $settings
     * @return void
     */
    protected function onlyCheck($slug, array $settings = [])
    {
        foreach (AlertManager::$checks as $check) {
            config(['horizon.alerts.checks.'.app($check)->slug() => ['enabled' => false]]);
        }

        config(['horizon.alerts.checks.'.$slug => array_merge(['enabled' => true], $settings)]);

        $this->fakeNotifier();
    }

    /**
     * Pretend a supervisor of the given master works the given pools of queues.
     *
     * @param  array<string, int>  $processes
     * @param  string  $status
     * @param  string  $master
     * @return void
     */
    protected function workPools(array $processes, $status = 'running', $master = 'master-1')
    {
        $supervisors = Mockery::mock(SupervisorRepository::class);

        $supervisors->shouldReceive('all')->andReturn([(object) [
            'name' => $master.':supervisor-1',
            'master' => $master,
            'status' => $status,
            'processes' => $processes,
            'options' => [],
        ]]);

        $this->app->instance(SupervisorRepository::class, $supervisors);
    }

    /**
     * Pretend the given master supervisors reported in, keyed by name with their status.
     *
     * @param  array<string, string>  $masters
     * @return void
     */
    protected function runningMasters(array $masters)
    {
        $repository = Mockery::mock(MasterSupervisorRepository::class);

        $repository->shouldReceive('all')->andReturn(collect($masters)->map(fn ($status, $name) => (object) [
            'name' => $name, 'status' => $status, 'environment' => 'testing', 'supervisors' => [],
        ])->values()->all());

        $this->app->instance(MasterSupervisorRepository::class, $repository);
    }

    /**
     * Put jobs pushed at the given time, now by default, on the given ready queue.
     *
     * @param  string  $queue
     * @param  int  $count
     * @param  int|null  $pushedAt
     * @return void
     */
    protected function ready($queue, $count = 1, $pushedAt = null)
    {
        foreach (range(1, $count) as $index) {
            Redis::connection('default')->rpush('queues:'.$queue, json_encode([
                'uuid' => (string) Str::uuid(),
                'displayName' => 'App\Jobs\Measured',
                'attempts' => 0,
                'pushedAt' => (string) ($pushedAt ?? Carbon::now()->getTimestamp()),
            ]));
        }
    }

    /**
     * Get the keys of the alerts of the given check that are pending, held or sent.
     *
     * @param  string  $check
     * @return array<int, string>
     */
    protected function keysOf($check)
    {
        return array_keys($this->alertsOf($check));
    }

    /**
     * Record notifications instead of sending them.
     *
     * @return \Laravel\Horizon\Tests\Feature\Alerts\Fakes\FakeNotifier
     */
    protected function fakeNotifier()
    {
        $this->app->instance(AlertNotifier::class, $this->notifier = new FakeNotifier);

        $this->app->forgetInstance(AlertManager::class);

        return $this->notifier;
    }

    /**
     * Run the alert checks.
     *
     * @param  bool  $outsideFleet
     * @return array|null
     */
    protected function runChecks($outsideFleet = false)
    {
        return app(AlertManager::class)->run($outsideFleet);
    }

    /**
     * Get the stored states of the alerts, keyed by alert key.
     *
     * @return array<string, \Laravel\Horizon\Alerts\AlertState>
     */
    protected function states()
    {
        return app(AlertRepository::class)->states();
    }

    /**
     * Get the alerts of the given check that are pending, held or sent, keyed by alert key.
     *
     * @param  string  $check
     * @return array<string, \Laravel\Horizon\Alerts\Alert>
     */
    protected function alertsOf($check)
    {
        return collect($this->states())
            ->filter(fn ($state) => $state->alert->check === $check)
            ->map(fn ($state) => $state->alert)
            ->all();
    }
}
