<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Exceptions\RetryWindowExpired;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\IntegrationTest;

class RetryWindowExpiredTest extends IntegrationTest
{
    use CapturesJobLogs;

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);
    }

    public function test_job_picked_up_after_its_retry_until_is_explained()
    {
        $original = null;

        Event::listen(JobFailed::class, function ($event) use (&$original) {
            $original = $event->exception;
        });

        $this->freezeAtTheStartOfASecond();

        $id = Queue::push(new Jobs\RetryWindowJob(60));

        $this->travel(600)->seconds();
        $this->work();

        $message = Jobs\RetryWindowJob::class.' never ran: its retryUntil() allowed 60s from dispatch, but a worker only picked it up 600s after dispatch.';

        $failed = app(JobRepository::class)->findFailed($id);

        $this->assertStringStartsWith(RetryWindowExpired::class.': '.$message, $failed->exception);
        $this->assertSame(MaxAttemptsExceededException::class, get_class($original));

        $record = $this->recordFor('job.failed');

        $this->assertSame(RetryWindowExpired::class, $record['context']['exception']);
        $this->assertSame($message, $record['context']['message']);
        $this->assertSame('retry_until_expired', $record['context']['reason']);
        $this->assertSame(60, $record['context']['retry_window_seconds']);
        $this->assertSame(600, $record['context']['seconds_since_dispatch']);
        $this->assertSame(540, $record['context']['late_by_seconds']);
        $this->assertSame(1, $record['context']['attempt']);
        $this->assertTrue($record['context']['never_ran']);
        $this->assertIsInt($record['context']['retry_until']);
    }

    public function test_retried_job_picked_up_after_its_retry_until_is_explained()
    {
        $this->freezeAtTheStartOfASecond();

        $id = Queue::push(new Jobs\RetryWindowJob(60, true));

        $this->work();
        $this->travel(600)->seconds();
        $this->work();

        $this->assertStringStartsWith(
            RetryWindowExpired::class.': '.Jobs\RetryWindowJob::class.' was not retried: its retryUntil() allowed 60s from dispatch, but a worker only picked up attempt 2 600s after dispatch.',
            app(JobRepository::class)->findFailed($id)->exception
        );

        $this->assertSame(2, $this->recordFor('job.failed')['context']['attempt']);
        $this->assertFalse($this->recordFor('job.failed')['context']['never_ran']);
    }

    public function test_other_max_attempt_failures_are_unchanged()
    {
        $id = Queue::push(new Jobs\ReleasingNowJob);

        $this->work(3);

        $this->assertStringStartsWith(
            MaxAttemptsExceededException::class, app(JobRepository::class)->findFailed($id)->exception
        );
        $this->assertArrayNotHasKey('reason', $this->recordFor('job.failed')['context']);
    }

    public function test_dispatch_warns_when_the_delay_passes_the_retry_until()
    {
        $this->freezeAtTheStartOfASecond();

        $id = Queue::later(120, new Jobs\RetryWindowJob(60));

        $record = $this->recordFor('job.retry_until_before_available');

        $this->assertSame('warning', $record['level']);
        $this->assertSame($id, $record['context']['job_id']);
        $this->assertSame(120, $record['context']['delay']);
        $this->assertSame(60, $record['context']['retry_window_seconds']);
    }

    public function test_dispatch_does_not_warn_when_the_job_is_available_in_time()
    {
        Queue::later(30, new Jobs\RetryWindowJob(60));
        Queue::push(new Jobs\RetryWindowJob(60));

        $this->assertNull($this->recordFor('job.retry_until_before_available'));
    }

    /**
     * Freeze time just after a second starts, so it matches the microtime() based "pushedAt" of the payload.
     */
    protected function freezeAtTheStartOfASecond()
    {
        usleep((int) ((1 - fmod(microtime(true), 1)) * 1000000) + 1000);

        $this->freezeSecond();
    }

    protected function workerOptions()
    {
        return tap(parent::workerOptions(), function ($options) {
            $options->maxTries = 3;
        });
    }
}
