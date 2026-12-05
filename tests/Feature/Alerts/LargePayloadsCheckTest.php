<?php

namespace Laravel\Horizon\Tests\Feature\Alerts;

use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\JobWithArguments;

class LargePayloadsCheckTest extends AlertTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['horizon.payloads.warn_bytes' => 2000]);
    }

    public function test_large_payloads_fires_when_enough_large_payloads_were_pushed_in_the_window()
    {
        $this->onlyCheck('large_payloads', ['threshold' => 3]);

        $this->pushLarge(2);
        Queue::push(new BasicJob);

        $this->runChecks();
        $this->assertSame([], $this->keysOf('large_payloads'));

        $this->pushLarge(1, 'emails');
        $this->runChecks();

        $alert = $this->states()['large_payloads:payloads']->alert;

        $this->assertSame('warning', $alert->severity);
        $this->assertSame('3 large payloads were pushed', $alert->title);
        $this->assertStringContainsString(JobWithArguments::class.' (3)', $alert->summary);
        $this->assertSame([3, [JobWithArguments::class], 3, 3600, 2000], [
            $alert->context['payloads'], $alert->context['jobs'], $alert->context['threshold'], $alert->context['window'], $alert->context['warn_bytes'],
        ]);
        $this->assertGreaterThan(2000, $alert->context['largest']);
    }

    public function test_large_payloads_recovers_once_they_left_the_window()
    {
        $this->onlyCheck('large_payloads', ['threshold' => 2, 'window' => 600]);

        $this->pushLarge(2);
        $this->runChecks();
        $this->assertSame(['large_payloads:payloads'], $this->keysOf('large_payloads'));

        $this->travel(601)->seconds();
        $this->runChecks();

        $this->assertSame([], $this->keysOf('large_payloads'));
    }

    public function test_large_payloads_is_not_running_without_a_warning_size_or_payload_sizes()
    {
        config(['horizon.payloads.warn_bytes' => 0]);
        $this->onlyCheck('large_payloads');
        $this->runChecks();

        $this->assertStringContainsString('warn_bytes', app(AlertRepository::class)->checkStatuses()['large_payloads']['unavailable']);

        config(['horizon.payloads.enabled' => false]);
        $this->runChecks();

        $this->assertStringContainsString('horizon.payloads.enabled', app(AlertRepository::class)->checkStatuses()['large_payloads']['unavailable']);
    }

    /**
     * Push the given number of jobs with large payloads.
     *
     * @param  int  $count
     * @param  string  $queue
     * @return void
     */
    protected function pushLarge($count, $queue = 'default')
    {
        foreach (range(1, $count) as $index) {
            Queue::push(new JobWithArguments(str_repeat('a', 3000), 1, 'secret'), '', $queue);
        }
    }
}
