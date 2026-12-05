<?php

namespace Laravel\Horizon\Tests\Controller;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;

class RescheduleJobControllerTest extends ControllerTest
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
        $id = Queue::later(60, new BasicJob);

        $availableAt = CarbonImmutable::now()->addDay()->startOfSecond();

        $this->actingAs((new Fakes\User)->forceFill(['id' => 7]))
            ->postJson('/horizon/api/jobs/'.$id.'/reschedule', ['available_at' => $availableAt->toIso8601String()])
            ->assertOk()
            ->assertExactJson(['available_at' => $availableAt->getTimestamp(), 'performed' => false]);

        $this->assertEquals($availableAt->getTimestamp(), $this->score());
        $this->assertEquals($availableAt->getTimestamp(), app(JobRepository::class)->getJobs([$id])->first()->available_at);
        $this->assertSame(7, $this->recordFor('job.rescheduled')['context']['user']);
        $this->assertSame('dashboard', $this->recordFor('job.rescheduled')['context']['origin']);
    }

    public function test_a_delayed_job_can_be_rescheduled_to_a_unix_timestamp_or_by_a_delay()
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now());

        $id = Queue::later(60, new BasicJob);

        $availableAt = time() + 3600;

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/jobs/'.$id.'/reschedule', ['available_at' => (string) $availableAt])
            ->assertOk();

        $this->assertEquals($availableAt, $this->score());

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/jobs/'.$id.'/reschedule', ['delay' => 120])
            ->assertOk();

        $this->assertEquals(CarbonImmutable::now()->getTimestamp() + 120, $this->score());
    }

    public function test_a_job_rescheduled_to_a_past_time_runs_now()
    {
        $id = Queue::later(60, new BasicJob);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/jobs/'.$id.'/reschedule', ['available_at' => CarbonImmutable::now()->subMinute()->toIso8601String()])
            ->assertOk()
            ->assertJson(['performed' => true]);

        $this->assertSame(0, Redis::connection()->zcard('queues:default:delayed'));
        $this->assertSame(1, Redis::connection()->llen('queues:default'));
    }

    public function test_unknown_jobs_can_not_be_rescheduled()
    {
        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/jobs/missing/reschedule', ['delay' => 60])
            ->assertNotFound();
    }

    public function test_jobs_that_are_not_delayed_can_not_be_rescheduled()
    {
        $id = Queue::push(new BasicJob);

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/jobs/'.$id.'/reschedule', ['delay' => 60])
            ->assertStatus(422);
    }

    public function test_jobs_that_are_no_longer_delayed_can_not_be_rescheduled()
    {
        $id = Queue::later(60, new BasicJob);

        Redis::connection()->del('queues:default:delayed');

        $this->actingAs(new Fakes\User)
            ->postJson('/horizon/api/jobs/'.$id.'/reschedule', ['delay' => 600])
            ->assertStatus(409);
    }

    public function test_the_time_must_be_valid()
    {
        $id = Queue::later(60, new BasicJob);

        foreach ([[], ['available_at' => 'tomorrow'], ['available_at' => ''], ['available_at' => '-60'], ['delay' => '1.5'], ['delay' => 'soon']] as $body) {
            $this->actingAs(new Fakes\User)
                ->postJson('/horizon/api/jobs/'.$id.'/reschedule', $body)
                ->assertStatus(422);
        }

        $this->assertEqualsWithDelta(time() + 60, $this->score(), 2);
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
