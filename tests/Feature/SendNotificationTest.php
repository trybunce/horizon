<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Notification;
use Laravel\Horizon\Contracts\LongWaitDetectedNotification as LongWaitDetectedNotificationContract;
use Laravel\Horizon\Events\LongWaitDetected;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Lock;
use Laravel\Horizon\Notifications\LongWaitDetected as LongWaitDetectedNotification;
use Laravel\Horizon\Tests\IntegrationTest;
use RuntimeException;

class SendNotificationTest extends IntegrationTest
{
    protected function tearDown(): void
    {
        Horizon::$email = null;

        parent::tearDown();
    }

    public function test_a_failed_send_does_not_silence_the_notification()
    {
        Notification::fake();

        Horizon::routeMailNotificationsTo('taylor@laravel.com');

        $this->app->bind(LongWaitDetectedNotificationContract::class, FailingOnceNotification::class);

        FailingOnceNotification::$failures = 1;

        try {
            event(new LongWaitDetected('redis', 'default', 120));

            $this->fail('The notification did not fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('Mail server down', $e->getMessage());
        }

        $this->assertFalse(app(Lock::class)->exists('notification:'.md5('redisdefault')));

        event(new LongWaitDetected('redis', 'default', 120));

        Notification::assertSentOnDemandTimes(FailingOnceNotification::class, 1);
    }

    public function test_a_sent_notification_is_not_sent_again_for_five_minutes()
    {
        Notification::fake();

        Horizon::routeMailNotificationsTo('taylor@laravel.com');

        event(new LongWaitDetected('redis', 'default', 120));
        event(new LongWaitDetected('redis', 'default', 120));

        Notification::assertSentOnDemandTimes(LongWaitDetectedNotification::class, 1);
        $this->assertTrue(app(Lock::class)->exists('notification:'.md5('redisdefault')));
    }
}

class FailingOnceNotification extends LongWaitDetectedNotification implements LongWaitDetectedNotificationContract
{
    public static $failures = 0;

    public function via($notifiable)
    {
        if (static::$failures-- > 0) {
            throw new RuntimeException('Mail server down');
        }

        return parent::via($notifiable);
    }
}
