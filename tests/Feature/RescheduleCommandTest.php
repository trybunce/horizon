<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\IntegrationTest;

class RescheduleCommandTest extends IntegrationTest
{
    use CapturesJobLogs;

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_delayed_job_can_be_rescheduled_to_an_iso_8601_time()
    {
        $id = Queue::later(60, new Jobs\BasicJob);

        $availableAt = CarbonImmutable::now()->addDay()->startOfSecond();

        $this->artisan('horizon:reschedule', ['id' => $id, 'when' => $availableAt->toIso8601String()])
            ->expectsOutputToContain("The job [{$id}] will run at {$availableAt->toIso8601String()}.")
            ->assertExitCode(0);

        $this->assertEquals($availableAt->getTimestamp(), $this->score());
        $this->assertSame('command', $this->recordFor('job.rescheduled')['context']['origin']);
    }

    public function test_a_delayed_job_can_be_rescheduled_by_seconds_from_now()
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now());

        $id = Queue::later(60, new Jobs\BasicJob);

        $this->artisan('horizon:reschedule', ['id' => $id, 'when' => '3600'])->assertExitCode(0);

        $this->assertEquals(CarbonImmutable::now()->getTimestamp() + 3600, $this->score());
    }

    public function test_a_job_rescheduled_to_now_runs_right_away()
    {
        $id = Queue::later(60, new Jobs\BasicJob);

        $this->artisan('horizon:reschedule', ['id' => $id, 'when' => '0'])
            ->expectsOutputToContain("The job [{$id}] was moved onto its queue to run now.")
            ->assertExitCode(0);

        $this->assertSame(1, Redis::connection()->llen('queues:default'));
    }

    public function test_jobs_that_can_not_be_rescheduled_are_refused()
    {
        $pending = Queue::push(new Jobs\BasicJob);

        $this->artisan('horizon:reschedule', ['id' => 'missing', 'when' => '60'])
            ->expectsOutputToContain('The job [missing] could not be found.')
            ->assertExitCode(1);

        $this->artisan('horizon:reschedule', ['id' => $pending, 'when' => '60'])
            ->expectsOutputToContain('Only delayed jobs on a Redis connection can be rescheduled.')
            ->assertExitCode(1);

        $this->artisan('horizon:reschedule', ['id' => $pending, 'when' => 'tomorrow'])
            ->expectsOutputToContain('The time must be an ISO 8601 date and time or a number of seconds from now.')
            ->assertExitCode(1);
    }

    /**
     * Get the time the delayed job on the default queue becomes available.
     *
     * @return float|null
     */
    protected function score()
    {
        return array_values(Redis::connection()->zrange('queues:default:delayed', 0, -1, ['withscores' => true]))[0] ?? null;
    }
}
