<?php

namespace Laravel\Horizon\Alerts;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;

class WebhookChannel
{
    /**
     * POST the notification as JSON to the webhook URL, which only ever comes from the configuration.
     *
     * @param  mixed  $notifiable
     * @param  \Illuminate\Notifications\Notification  $notification
     * @return void
     *
     * @throws \Illuminate\Http\Client\RequestException
     * @throws \Illuminate\Http\Client\ConnectionException
     */
    public function send($notifiable, Notification $notification)
    {
        if (! method_exists($notification, 'toWebhook') || blank($url = $notifiable->routeNotificationFor(static::class))) {
            return;
        }

        Http::timeout(max(1, (int) config('horizon.alerts.channels.webhook_timeout', 5)))
            ->withHeaders((array) config('horizon.alerts.channels.webhook_headers', []))
            ->acceptJson()
            ->asJson()
            ->post($url, $notification->toWebhook($notifiable))
            ->throw();
    }
}
