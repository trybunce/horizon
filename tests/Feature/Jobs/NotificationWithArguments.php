<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class NotificationWithArguments extends Notification
{
    use Queueable;

    public function __construct(
        public $invoice,
    ) {
    }

    public function via($notifiable)
    {
        return ['mail'];
    }
}
