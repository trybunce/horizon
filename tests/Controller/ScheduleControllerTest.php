<?php

namespace Laravel\Horizon\Tests\Controller;

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Jobs\RunScheduledTask;
use Laravel\Horizon\ScheduledTask;
use Laravel\Horizon\Tests\ControllerTest;
use PHPUnit\Framework\Attributes\DataProvider;

class ScheduleControllerTest extends ControllerTest
{
    /**
     * The minute the tests start in.
     *
     * @var int
     */
    protected $minute = 1796119200;

    /**
     * The ID of the registered task.
     *
     * @var string
     */
    protected $id;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::createFromTimestamp($this->minute));

        $task = (new Schedule('UTC'))->command('inspire')->everyFiveMinutes()->withoutOverlapping();

        $this->id = ScheduledTask::id($task);

        resolve(ScheduleRepository::class)->startTick('scheduler-1', 'production', $this->minute);
        resolve(ScheduleRepository::class)->register([ScheduledTask::describe($task)], 'scheduler-1', $this->minute);
    }

    public function test_the_schedule_lists_each_task_with_its_timing_last_run_and_marks()
    {
        $repository = resolve(ScheduleRepository::class);
        $repository->record($this->id, $this->minute, ['status' => 'running', 'started_at' => $this->minute + 1, 'host' => 'scheduler-1'], 1);
        $repository->record($this->id, $this->minute, ['status' => 'ran', 'duration' => 1.5, 'exit_code' => 0, 'host' => 'scheduler-1']);

        $this->travelTo(CarbonImmutable::createFromTimestamp($this->minute + 400));
        $repository->startTick('scheduler-1', 'production', $this->minute + 360);

        $response = $this->actingAs(new Fakes\User)->getJson('/horizon/api/schedule');

        $response->assertOk();
        $response->assertJsonPath('stalled', false);
        $response->assertJsonPath('last_tick', ['host' => 'scheduler-1', 'at' => $this->minute + 400]);
        $response->assertJsonPath('hosts.0.host', 'scheduler-1');
        $response->assertJsonPath('hosts.0.environment', 'production');

        $task = $response->json('tasks.0');
        $this->assertSame($this->id, $task['id']);
        $this->assertSame('php artisan inspire', $task['name']);
        $this->assertSame('command', $task['type']);
        $this->assertSame('*/5 * * * *', $task['expression']);
        $this->assertSame('UTC', $task['timezone']);
        $this->assertTrue($task['flags']['without_overlapping']);
        $this->assertFalse($task['paused']);
        $this->assertSame($this->minute + 600, $task['next_due']);
        $this->assertSame(['ran', 'missed'], array_column($task['marks'], 'status'));
        $this->assertSame([$this->minute, $this->minute + 300], array_column($task['marks'], 'minute'));
        $this->assertSame('ran', $task['last_run']['status']);
        $this->assertSame($this->minute + 1, $task['last_run']['at']);
        $this->assertEquals(1.5, $task['last_run']['duration']);
        $this->assertSame([], $task['runs']);
    }

    public function test_the_schedule_is_stalled_when_no_scheduler_started_a_tick_for_two_minutes()
    {
        $this->travelTo(CarbonImmutable::createFromTimestamp($this->minute + 121));

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/schedule')->assertJsonPath('stalled', true);
    }

    public function test_run_now_queues_the_task_on_the_configured_connection_and_queue()
    {
        Queue::fake();

        config(['horizon.schedule.connection' => 'redis', 'horizon.schedule.queue' => 'scheduled']);

        $user = (new Fakes\User)->forceFill(['name' => 'Taylor', 'email' => 'taylor@laravel.com']);

        $response = $this->actingAs($user)->postJson('/horizon/api/schedule/'.$this->id.'/run');

        $response->assertOk();
        $response->assertJsonPath('queued', true);
        $this->assertNotEmpty($run = $response->json('run'));

        Queue::assertPushedOn('scheduled', RunScheduledTask::class, fn ($job) => $job->task === $this->id && $job->run === $run && $job->connection === 'redis');

        $runs = resolve(ScheduleRepository::class)->runs($this->id);
        $this->assertSame([$run], array_keys($runs));
        $this->assertSame('queued', $runs[$run]['status']);
        $this->assertSame('Taylor', $runs[$run]['by']);
        $this->assertSame($this->minute, $runs[$run]['queued_at']);

        $this->actingAs($user)->getJson('/horizon/api/schedule')->assertJsonPath('tasks.0.runs.0.run', $run);
    }

    public function test_run_now_uses_the_application_queue_defaults_and_records_the_email_without_a_name()
    {
        Queue::fake();

        config(['queue.default' => 'redis']);

        $response = $this->actingAs((new Fakes\User)->forceFill(['email' => 'taylor@laravel.com']))
            ->postJson('/horizon/api/schedule/'.$this->id.'/run');

        Queue::assertPushed(RunScheduledTask::class, fn ($job) => $job->connection === 'redis' && is_null($job->queue));

        $this->assertSame('taylor@laravel.com', resolve(ScheduleRepository::class)->runs($this->id)[$response->json('run')]['by']);
    }

    #[DataProvider('connectionsThatDoNotQueue')]
    public function test_run_now_refuses_connections_that_do_not_queue_jobs_for_a_worker($driver)
    {
        Queue::fake();

        config(['queue.connections.local' => ['driver' => $driver], 'horizon.schedule.connection' => 'local']);

        $this->actingAs(new Fakes\User)->postJson('/horizon/api/schedule/'.$this->id.'/run')->assertStatus(422);

        Queue::assertNothingPushed();
        $this->assertSame([], resolve(ScheduleRepository::class)->runs($this->id));
    }

    public static function connectionsThatDoNotQueue()
    {
        return [['sync'], ['deferred'], ['null']];
    }

    public function test_unknown_tasks_are_not_found()
    {
        Queue::fake();

        $this->actingAs(new Fakes\User)->postJson('/horizon/api/schedule/unknown/run')->assertNotFound();
        $this->actingAs(new Fakes\User)->postJson('/horizon/api/schedule/unknown/pause')->assertNotFound();

        Queue::assertNothingPushed();
        $this->assertSame([], resolve(ScheduleRepository::class)->paused());
    }

    public function test_the_schedule_is_not_found_when_the_feature_is_off()
    {
        Queue::fake();

        config(['horizon.schedule.enabled' => false]);

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/schedule')->assertNotFound();
        $this->actingAs(new Fakes\User)->postJson('/horizon/api/schedule/'.$this->id.'/run')->assertNotFound();
        $this->actingAs(new Fakes\User)->postJson('/horizon/api/schedule/'.$this->id.'/pause')->assertNotFound();

        Queue::assertNothingPushed();
    }

    public function test_a_task_can_be_paused_and_resumed()
    {
        $this->actingAs(new Fakes\User)->postJson('/horizon/api/schedule/'.$this->id.'/pause')->assertExactJson(['paused' => true]);

        $this->assertTrue(resolve(ScheduleRepository::class)->isPaused($this->id));
        $this->actingAs(new Fakes\User)->getJson('/horizon/api/schedule')->assertJsonPath('tasks.0.paused', true);

        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/schedule/'.$this->id.'/pause')->assertExactJson(['paused' => false]);

        $this->assertFalse(resolve(ScheduleRepository::class)->isPaused($this->id));
    }

    public function test_run_now_and_pause_require_access_to_horizon()
    {
        Queue::fake();

        Horizon::auth(fn () => false);

        $this->actingAs(new Fakes\User)->postJson('/horizon/api/schedule/'.$this->id.'/run')->assertForbidden();
        $this->actingAs(new Fakes\User)->postJson('/horizon/api/schedule/'.$this->id.'/pause')->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertFalse(resolve(ScheduleRepository::class)->isPaused($this->id));
    }
}
