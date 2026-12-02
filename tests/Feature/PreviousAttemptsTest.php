<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Tests\IntegrationTest;

class PreviousAttemptsTest extends IntegrationTest
{
    public function test_failure_of_an_attempt_that_will_be_retried_is_recorded()
    {
        $id = Queue::push(new Jobs\RetryingJob);
        $this->work();

        $attempts = $this->previousAttempts($id);

        $this->assertCount(1, $attempts);
        $this->assertSame(1, $attempts[0]['attempt']);
        $this->assertSame('exception', $attempts[0]['type']);
        $this->assertSame('RuntimeException', $attempts[0]['class']);
        $this->assertSame('Attempt failed', $attempts[0]['message']);
        $this->assertStringContainsString('RuntimeException: Attempt failed', $attempts[0]['trace']);
    }

    public function test_only_the_most_recent_attempts_are_kept()
    {
        config(['horizon.attempt_exceptions' => 2]);

        $id = Queue::push(new Jobs\RetryingJob);
        $this->work(3);

        $this->assertSame([1, 2], array_column($this->previousAttempts($id), 'attempt'));
    }

    public function test_final_failure_is_not_recorded_as_a_previous_attempt()
    {
        $id = Queue::push(new Jobs\FailingJob);
        $this->work();

        $this->assertSame([], $this->previousAttempts($id));
    }

    public function test_nothing_is_recorded_when_turned_off()
    {
        config(['horizon.attempt_exceptions' => 0]);

        $id = Queue::push(new Jobs\RetryingJob);
        $this->work();

        $this->assertSame([], $this->previousAttempts($id));
    }

    public function test_timeout_of_an_attempt_that_will_be_retried_is_recorded()
    {
        $id = Queue::push(new Jobs\BasicJob);
        $job = Queue::connection('redis')->pop('default');

        event(new JobTimedOut('redis', $job, 60));

        $attempts = $this->previousAttempts($id);

        $this->assertCount(1, $attempts);
        $this->assertSame('timeout', $attempts[0]['type']);
        $this->assertSame(
            property_exists(JobTimedOut::class, 'timeout') ? 'Job timed out after 60s' : 'Job timed out',
            $attempts[0]['message']
        );
    }

    protected function previousAttempts($id): array
    {
        return json_decode(Redis::connection('horizon')->hget($id, 'previous_attempts') ?: '[]', true);
    }
}
