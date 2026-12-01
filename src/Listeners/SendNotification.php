<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Support\Facades\Notification;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Lock;
use Throwable;

class SendNotification
{
    /**
     * Handle the event.
     *
     * The lock that keeps the notification from repeating for five minutes is only
     * kept once it was sent, so a failed send is tried again the next time.
     *
     * @param  mixed  $event
     * @return void
     */
    public function handle($event)
    {
        $notification = $event->toNotification();

        $lock = app(Lock::class);

        if (! $lock->get($key = 'notification:'.$notification->signature(), 300)) {
            return;
        }

        try {
            Notification::route('slack', Horizon::$slackWebhookUrl)
                        ->route('nexmo', Horizon::$smsNumber)
                        ->route('mail', Horizon::$email)
                        ->notify($notification);
        } catch (Throwable $e) {
            $lock->release($key);

            throw $e;
        }
    }
}
