<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Tests\Feature\Concerns\CapturesJobLogs;
use Laravel\Horizon\Tests\IntegrationTest;

class MoveCommandTest extends IntegrationTest
{
    use CapturesJobLogs;

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->captureJobLogs($app);
    }

    public function test_jobs_can_be_moved_onto_another_queue()
    {
        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob);
        Queue::later(60, new Jobs\BasicJob);

        $this->artisan('horizon:move', ['queue' => 'default', 'target' => 'low', '--source' => 'both', '--limit' => 2])
            ->expectsOutputToContain('Moved 2 jobs from [redis:default] to [redis:low].')
            ->assertExitCode(0);

        $this->assertSame(2, Redis::connection()->llen('queues:low'));
        $this->assertSame(1, Redis::connection()->zcard('queues:default:delayed'));
        $this->assertSame('command', $this->recordFor('queue.jobs_moved')['context']['origin']);
        $this->assertSame($this->systemUser(), $this->recordFor('queue.jobs_moved')['context']['user']);
    }

    public function test_only_jobs_matching_the_class_are_moved_onto_the_target_connection()
    {
        config(['queue.connections.redis-long' => array_merge(config('queue.connections.redis'), ['retry_after' => 600])]);

        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\ConditionallyFailingJob);

        $this->artisan('horizon:move', [
            'queue' => 'default', 'target' => 'low', '--connection' => 'redis', '--to-connection' => 'redis-long', '--class' => 'Conditionally',
        ])
            ->expectsOutputToContain('Moved 1 job from [redis:default] to [redis-long:low].')
            ->assertExitCode(0);

        $this->assertSame(1, Redis::connection()->llen('queues:default'));
        $this->assertSame('redis-long', $this->recordFor('queue.jobs_moved')['context']['to_connection']);
    }

    public function test_a_dry_run_lists_the_jobs_that_would_be_moved()
    {
        $id = Queue::push(new Jobs\BasicJob);

        $this->artisan('horizon:move', ['queue' => 'default', 'target' => 'low', '--dry-run' => true])
            ->expectsTable(['ID', 'Job', 'Source'], [[$id, Jobs\BasicJob::class, 'ready']])
            ->expectsOutputToContain('1 job would be moved from [redis:default] to [redis:low].')
            ->assertExitCode(0);

        $this->assertSame(1, Redis::connection()->llen('queues:default'));
    }

    public function test_a_warning_is_shown_when_no_supervisor_works_the_target_queue()
    {
        $this->artisan('horizon:move', ['queue' => 'default', 'target' => 'nowhere'])
            ->expectsOutputToContain('No supervisor of this environment works the [redis:nowhere] queue')
            ->assertExitCode(0);
    }

    public function test_invalid_moves_are_refused()
    {
        Queue::push(new Jobs\BasicJob);

        $this->artisan('horizon:move', ['queue' => 'default', 'target' => 'default'])
            ->expectsOutputToContain('The jobs can not be moved onto the queue they wait on.')
            ->assertExitCode(1);

        $this->artisan('horizon:move', ['queue' => 'default', 'target' => 'low', '--limit' => 'all'])
            ->expectsOutputToContain('The limit must be between 1 and 10000.')
            ->assertExitCode(1);

        $this->assertSame(1, Redis::connection()->llen('queues:default'));
    }

    /**
     * Get the name of the system user running the tests.
     *
     * @return string|null
     */
    protected function systemUser()
    {
        return function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid())['name'] : null;
    }
}
