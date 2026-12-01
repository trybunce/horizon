<?php

namespace Laravel\Horizon\Alerts;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Notification;
use Laravel\Horizon\Contracts\AlertNotification;
use Laravel\Horizon\Exceptions\AlertDeliveryFailed;
use Laravel\Horizon\Horizon;
use Throwable;

class AlertNotifier
{
    /**
     * The channels alerts can be sent down, with their notification driver.
     *
     * @var array<string, string>
     */
    const CHANNELS = [
        'mail' => 'mail',
        'slack' => 'slack',
        'sms' => 'nexmo',
        'webhook' => WebhookChannel::class,
    ];

    /**
     * Get the destination of each channel that has one.
     *
     * An empty mail, Slack or SMS channel falls back to the route given to Horizon for its own notifications.
     *
     * @return array<string, string>
     */
    public function destinations()
    {
        $channels = (array) config('horizon.alerts.channels', []);

        return array_filter([
            'mail' => filled($channels['mail'] ?? null) ? $channels['mail'] : Horizon::$email,
            'slack' => filled($channels['slack'] ?? null) ? $channels['slack'] : Horizon::$slackWebhookUrl,
            'sms' => filled($channels['sms'] ?? null) ? $channels['sms'] : Horizon::$smsNumber,
            'webhook' => $channels['webhook'] ?? null,
        ], fn ($destination) => filled($destination));
    }

    /**
     * Get the channels alerts of the given severity go to, with their destinations.
     *
     * A severity listed in the routes goes to the listed channels that have a destination only.
     * A severity that is not listed goes to every channel.
     *
     * @param  string  $severity
     * @return array<string, string>
     */
    public function channelsFor($severity)
    {
        $routes = (array) config('horizon.alerts.routes', []);

        if (! array_key_exists($severity, $routes)) {
            return $this->destinations();
        }

        return array_intersect_key($this->destinations(), array_flip(array_map('strval', (array) $routes[$severity])));
    }

    /**
     * Send the given alert down the channels of its severity, one channel at a time.
     *
     * A channel that fails does not keep the others from getting the alert. Failures are
     * reported and named by their channel and exception class only, as their messages
     * may hold the webhook URL, tokens or the body of a response.
     *
     * @param  \Laravel\Horizon\Alerts\Alert  $alert
     * @param  string  $state
     * @param  bool  $repeat
     * @param  int  $seconds
     * @param  bool  $test
     * @return array{sent: array<int, string>, failed: array<string, string>}
     */
    public function send(Alert $alert, $state, $repeat = false, $seconds = 0, $test = false)
    {
        $sent = $failed = [];

        $notification = Container::getInstance()->make(AlertNotification::class, [
            'alert' => $alert,
            'state' => $state,
            'repeat' => $repeat,
            'seconds' => $seconds,
            'test' => $test,
        ]);

        foreach ($this->channelsFor($alert->severity) as $channel => $destination) {
            try {
                Notification::route(static::CHANNELS[$channel], $destination)->notifyNow($notification);

                $sent[] = $channel;
            } catch (Throwable $e) {
                report(new AlertDeliveryFailed($channel, get_class($e)));

                $failed[$channel] = class_basename($e);
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }
}
