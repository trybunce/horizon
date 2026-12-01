<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Horizon\Alerts\Alert;
use Laravel\Horizon\Alerts\AlertNotifier;
use Laravel\Horizon\Alerts\WebhookChannel;
use Laravel\Horizon\Contracts\AlertNotification as AlertNotificationContract;
use Laravel\Horizon\Exceptions\AlertDeliveryFailed;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Notifications\AlertNotification;

class AlertNotificationTest extends AlertTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'horizon.name' => 'Shop',
            'horizon.alerts.channels' => ['mail' => null, 'slack' => null, 'sms' => null, 'webhook' => null],
        ]);
    }

    public function test_an_alert_goes_to_every_configured_channel()
    {
        Notification::fake();

        $this->configureChannels();

        $result = app(AlertNotifier::class)->send($this->alert(), 'firing');

        $this->assertSame(['mail', 'slack', 'sms', 'webhook'], $result['sent']);
        $this->assertSame([
            'mail' => 'ops@example.com',
            'slack' => 'https://hooks.slack.com/services/T0/B0/x',
            'nexmo' => '+15555550100',
            WebhookChannel::class => 'https://example.com/hooks/horizon',
        ], $this->routesSent());
    }

    public function test_empty_channels_fall_back_to_horizons_notification_routes()
    {
        Notification::fake();

        Horizon::routeMailNotificationsTo('taylor@laravel.com');
        Horizon::routeSlackNotificationsTo('https://hooks.slack.com/services/T0/B0/fallback', '#ops');
        Horizon::routeSmsNotificationsTo('+15555550199');

        app(AlertNotifier::class)->send($this->alert(), 'firing');

        $this->assertSame([
            'mail' => 'taylor@laravel.com',
            'slack' => 'https://hooks.slack.com/services/T0/B0/fallback',
            'nexmo' => '+15555550199',
        ], $this->routesSent());
    }

    public function test_routes_narrow_the_channels_of_a_severity_and_other_severities_go_everywhere()
    {
        Notification::fake();

        $this->configureChannels(['webhook' => null]);
        config(['horizon.alerts.routes' => ['critical' => ['slack', 'sms'], 'warning' => ['slack']]]);

        $this->assertSame(['slack', 'sms'], app(AlertNotifier::class)->send($this->alert('critical'), 'firing')['sent']);
        $this->assertSame(['slack'], app(AlertNotifier::class)->send($this->alert('warning'), 'firing')['sent']);
        $this->assertSame(['mail', 'slack', 'sms'], app(AlertNotifier::class)->send($this->alert('info'), 'firing')['sent']);
    }

    public function test_a_route_naming_a_channel_without_a_destination_is_skipped()
    {
        Notification::fake();

        config([
            'horizon.alerts.channels.mail' => 'ops@example.com',
            'horizon.alerts.routes' => ['critical' => ['sms', 'mail']],
        ]);

        $this->assertSame(['sent' => ['mail'], 'failed' => []], app(AlertNotifier::class)->send($this->alert(), 'firing'));
        $this->assertSame(['mail' => 'ops@example.com'], $this->routesSent());
    }

    public function test_the_webhook_receives_json_with_the_configured_headers_and_a_stable_key()
    {
        Http::fake();

        config([
            'app.env' => 'production',
            'horizon.alerts.channels.webhook' => 'https://example.com/hooks/horizon',
            'horizon.alerts.channels.webhook_headers' => ['Authorization' => 'Bearer secret-token'],
            'horizon.alerts.channels.webhook_timeout' => 3,
        ]);

        app(AlertNotifier::class)->send($this->alert(), 'firing', true, 1200);
        app(AlertNotifier::class)->send($this->alert(), 'resolved', false, 1500);

        $requests = Http::recorded()->map(fn ($pair) => $pair[0]);
        $bodies = $requests->map(fn ($request) => json_decode($request->body(), true));

        $this->assertCount(2, $requests);

        $requests->each(function (Request $request) {
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://example.com/hooks/horizon', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer secret-token'));
            $this->assertTrue($request->isJson());
        });

        $this->assertSame([
            'application' => 'Shop',
            'environment' => 'production',
            'state' => 'firing',
            'repeat' => true,
            'seconds' => 1200,
            'alert' => [
                'key' => 'queue_wait:redis:default',
                'check' => 'queue_wait',
                'severity' => 'critical',
                'title' => 'Long wait on redis:default',
                'summary' => 'The oldest job waited 95s.',
                'context' => ['queue' => 'default', 'wait' => 95],
                'url' => 'https://example.com/horizon/queues/default',
            ],
        ], $bodies[0]);

        $this->assertSame('resolved', $bodies[1]['state']);
        $this->assertFalse($bodies[1]['repeat']);
        $this->assertSame(1500, $bodies[1]['seconds']);
        $this->assertSame('queue_wait:redis:default', $bodies[1]['alert']['key']);
    }

    public function test_an_empty_context_is_sent_as_an_object()
    {
        Http::fake();

        config(['horizon.alerts.channels.webhook' => 'https://example.com/hooks/horizon']);

        app(AlertNotifier::class)->send(new Alert('a:b', 'a', 'info', 'Title', 'Summary'), 'firing');

        $this->assertStringContainsString('"context":{}', Http::recorded()[0][0]->body());
    }

    public function test_failed_channels_are_reported_while_the_others_still_get_the_alert()
    {
        Http::fake(['*' => Http::response('', 500)]);

        config([
            'mail.default' => 'array',
            'horizon.alerts.channels.mail' => 'ops@example.com',
            'horizon.alerts.channels.webhook' => 'https://example.com/hooks/horizon',
        ]);

        $this->assertSame(
            ['sent' => ['mail'], 'failed' => ['webhook' => 'RequestException']],
            app(AlertNotifier::class)->send($this->alert(), 'firing')
        );
    }

    public function test_a_failed_channel_is_reported_without_its_url_message_or_previous_exception()
    {
        if (! method_exists(Factory::class, 'failedConnection')) {
            $this->markTestSkipped('Requires Laravel 11.32 or newer.');
        }

        Exceptions::fake();
        Http::fake(['*' => Http::failedConnection()]);

        config(['horizon.alerts.channels.webhook' => 'https://example.com/hooks/secret-token']);

        $result = app(AlertNotifier::class)->send($this->alert(), 'firing');

        $this->assertSame(['webhook' => 'ConnectionException'], $result['failed']);

        Exceptions::assertNotReported(ConnectionException::class);
        Exceptions::assertReported(function (AlertDeliveryFailed $e) {
            return $e->channel === 'webhook'
                && $e->exceptionClass === ConnectionException::class
                && ! str_contains($e->getMessage(), 'secret-token')
                && ! str_contains($e->getMessage(), 'example.com')
                && is_null($e->getPrevious());
        });
    }

    public function test_the_subject_says_whether_the_alert_fires_still_fires_or_resolved()
    {
        $subject = fn ($state, $repeat) => (new AlertNotification($this->alert(), $state, $repeat, 300))->toMail(new AnonymousNotifiable)->subject;

        $this->assertSame('[critical] Shop: Long wait on redis:default', $subject('firing', false));
        $this->assertSame('[critical] Still firing: Shop: Long wait on redis:default', $subject('firing', true));
        $this->assertSame('[critical] Resolved: Shop: Long wait on redis:default', $subject('resolved', false));
    }

    public function test_the_recovery_says_how_long_the_alert_lasted()
    {
        $lines = (new AlertNotification($this->alert(), 'resolved', false, 1080))->toMail(new AnonymousNotifiable)->introLines;

        $this->assertContains('Resolved after 18 minutes.', $lines);
    }

    public function test_a_custom_notification_can_be_bound_to_change_the_wording()
    {
        Notification::fake();

        config(['horizon.alerts.channels.mail' => 'ops@example.com']);

        $this->app->bind(AlertNotificationContract::class, CustomAlertNotification::class);

        app(AlertNotifier::class)->send($this->alert(), 'firing');

        Notification::assertSentOnDemand(CustomAlertNotification::class);
    }

    /**
     * Configure a destination for every channel.
     *
     * @param  array  $overrides
     * @return void
     */
    protected function configureChannels(array $overrides = [])
    {
        config(['horizon.alerts.channels' => array_merge([
            'mail' => 'ops@example.com',
            'slack' => 'https://hooks.slack.com/services/T0/B0/x',
            'sms' => '+15555550100',
            'webhook' => 'https://example.com/hooks/horizon',
        ], $overrides)]);
    }

    /**
     * Get the routes of every alert notification sent on demand.
     *
     * @return array<string, string>
     */
    protected function routesSent()
    {
        $routes = [];

        Notification::sent(new AnonymousNotifiable, AlertNotification::class, function ($notification, $channels, $notifiable) use (&$routes) {
            $routes += $notifiable->routes;

            return true;
        });

        return $routes;
    }

    /**
     * Make an alert.
     *
     * @param  string  $severity
     * @return \Laravel\Horizon\Alerts\Alert
     */
    protected function alert($severity = 'critical')
    {
        return new Alert(
            'queue_wait:redis:default', 'queue_wait', $severity, 'Long wait on redis:default', 'The oldest job waited 95s.',
            ['queue' => 'default', 'wait' => 95], 'https://example.com/horizon/queues/default'
        );
    }
}

class CustomAlertNotification extends AlertNotification
{
    //
}
