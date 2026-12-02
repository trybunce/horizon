<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\JobInterrupted;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\QueueFailedOver;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Events\JobsMigrated;
use Laravel\Horizon\Jobs\RetryFailedJob;
use Laravel\Horizon\Tests\IntegrationTest;
use Monolog\Handler\TestHandler;
use RuntimeException;

class JobLifecycleLoggingTest extends IntegrationTest
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('logging.channels.queue', [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
            'level' => 'debug',
        ]);

        $app['config']->set('horizon.log_channel', 'queue');
    }

    public function test_nothing_is_logged_when_no_channel_is_configured()
    {
        config(['horizon.log_channel' => null, 'logging.default' => 'queue']);

        Queue::push(new Jobs\BasicJob);
        $this->work();

        $this->assertSame([], $this->records());
    }

    public function test_successful_job_logs_pending_reserved_and_completed_at_debug()
    {
        $id = Queue::push(new Jobs\BasicJob);
        $this->work();

        $records = $this->records();

        $this->assertSame(['job.pending', 'job.reserved', 'job.completed'], array_column($records, 'event'));
        $this->assertSame(['debug', 'debug', 'debug'], array_column($records, 'level'));
        $this->assertSame("[job:{$id}] queued onto [default]", $records[0]['message']);
        $this->assertSame([
            'event' => 'job.pending',
            'job_id' => $id,
            'job' => Jobs\BasicJob::class,
            'connection' => 'redis',
            'queue' => 'default',
        ], $records[0]['context']);
    }

    public function test_delayed_job_notes_its_delay()
    {
        if (version_compare(Application::VERSION, '12.11.0', '<')) {
            $this->markTestSkipped('Requires Laravel 12.11 or newer.');
        }

        $id = Queue::later(30, new Jobs\BasicJob);

        $this->assertSame("[job:{$id}] queued onto [default] (delayed 30s)", $this->records()[0]['message']);
    }

    public function test_released_job_logs_its_reason_and_delay_at_info()
    {
        $id = Queue::push(new Jobs\ReleasingJob);
        $this->work();

        $released = $this->recordFor('job.released');

        $this->assertSame('info', $released['level']);
        $this->assertSame("[job:{$id}] released back to [default] (reason=released, delay=10s)", $released['message']);
        $this->assertSame('released', $released['context']['reason']);
        $this->assertSame(10, $released['context']['delay']);
    }

    public function test_job_released_after_an_exception_logs_a_warning()
    {
        $id = Queue::push(new Jobs\RetryingJob);
        $this->work();

        $released = $this->recordFor('job.released');

        $this->assertSame('warning', $released['level']);
        $this->assertSame("[job:{$id}] released back to [default] (reason=exception, delay=0s)", $released['message']);
    }

    public function test_failed_job_logs_the_exception_at_error()
    {
        $id = Queue::push(new Jobs\FailingJob);
        $this->work();

        $failed = $this->recordFor('job.failed');

        $this->assertSame('error', $failed['level']);
        $this->assertSame("[job:{$id}] failed on [default] and will not be retried (Exception)", $failed['message']);
        $this->assertSame('Exception', $failed['context']['exception']);
        $this->assertSame('Job Failed', $failed['context']['message']);
        $this->assertNull($this->recordFor('job.completed'));
    }

    public function test_migrated_jobs_are_logged_at_info()
    {
        $payload = json_encode(['id' => 'migrated-1', 'displayName' => Jobs\BasicJob::class]);

        event((new JobsMigrated([$payload]))->connection('redis')->queue('default'));

        $migrated = $this->recordFor('job.migrated');

        $this->assertSame('info', $migrated['level']);
        $this->assertSame('[job:migrated-1] migrated to [default] and is ready to run', $migrated['message']);
    }

    public function test_retried_job_logs_the_new_job_id_against_the_failed_job()
    {
        $id = Queue::push(new Jobs\FailingJob);
        $this->work();

        dispatch(new RetryFailedJob($id));

        $retried = $this->recordFor('job.retried');

        $this->assertSame('info', $retried['level']);
        $this->assertSame($id, $retried['context']['job_id']);
        $this->assertNotSame($id, $retried['context']['retry_id']);
        $this->assertSame("[job:{$id}] retried as [job:{$retried['context']['retry_id']}]", $retried['message']);
    }

    public function test_timed_out_job_that_will_be_retried_logs_a_warning()
    {
        $id = Queue::push(new Jobs\BasicJob);
        $job = Queue::connection('redis')->pop('default');

        event(new JobTimedOut('redis', $job, 60));

        $timedOut = $this->recordFor('job.timed_out');

        $hasTimeout = property_exists(JobTimedOut::class, 'timeout');

        $this->assertSame('warning', $timedOut['level']);
        $this->assertSame($hasTimeout
            ? "[job:{$id}] timed out after 60s on [default] and will be retried"
            : "[job:{$id}] timed out on [default] and will be retried", $timedOut['message']);
        $this->assertSame($hasTimeout ? 60 : null, $timedOut['context']['timeout']);
        $this->assertTrue($timedOut['context']['will_retry']);
    }

    public function test_timed_out_job_that_failed_says_so()
    {
        $id = Queue::push(new Jobs\BasicJob);
        $job = Queue::connection('redis')->pop('default');
        $job->markAsFailed();

        event(new JobTimedOut('redis', $job, 60));

        $timedOut = $this->recordFor('job.timed_out');

        $this->assertSame(property_exists(JobTimedOut::class, 'timeout')
            ? "[job:{$id}] timed out after 60s on [default] and was marked as failed"
            : "[job:{$id}] timed out on [default] and was marked as failed", $timedOut['message']);
        $this->assertFalse($timedOut['context']['will_retry']);
    }

    public function test_expired_reservation_is_logged_instead_of_a_migration()
    {
        config(['queue.connections.redis.retry_after' => 90]);

        $id = Queue::push(new Jobs\BasicJob);
        $queue = Queue::connection('redis');
        $job = $queue->pop('default');

        Redis::connection()->zadd('queues:default:reserved', time() - 1, $job->getReservedJob());
        $queue->migrateExpiredJobs('queues:default:reserved', 'queues:default');

        $expired = $this->recordFor('job.reservation_expired');

        $this->assertSame('warning', $expired['level']);
        $this->assertSame("[job:{$id}] was still reserved when retry_after (90s) ran out and was put back on [default]", $expired['message']);
        $this->assertSame(90, $expired['context']['retry_after']);
        $this->assertSame(1, $expired['context']['attempt']);
        $this->assertNull($this->recordFor('job.migrated'));
    }

    public function test_interrupted_job_is_logged_and_its_release_carries_the_reason()
    {
        if (! class_exists(JobInterrupted::class)) {
            $this->markTestSkipped('Requires Laravel 13.7 or newer.');
        }

        $id = Queue::push(new Jobs\BasicJob);
        $job = Queue::connection('redis')->pop('default');

        event(new JobInterrupted('redis', $job, SIGTERM));
        $job->release(5);

        $interrupted = $this->recordFor('job.interrupted');

        $this->assertSame('info', $interrupted['level']);
        $this->assertSame("[job:{$id}] was interrupted by SIGTERM while running on [default]", $interrupted['message']);
        $this->assertSame('SIGTERM', $interrupted['context']['signal']);
        $this->assertSame('interrupted', $this->recordFor('job.released')['context']['reason']);
    }

    public function test_timeout_signal_is_not_logged_as_an_interruption()
    {
        if (! class_exists(JobInterrupted::class)) {
            $this->markTestSkipped('Requires Laravel 13.7 or newer.');
        }

        Queue::push(new Jobs\BasicJob);
        $job = Queue::connection('redis')->pop('default');

        event(new JobInterrupted('redis', $job, SIGALRM));

        $this->assertNull($this->recordFor('job.interrupted'));
    }

    public function test_failed_over_push_is_logged_once_per_outage()
    {
        if (! class_exists(QueueFailedOver::class)) {
            $this->markTestSkipped('Requires the failover queue driver.');
        }

        event(new QueueFailedOver('redis', new Jobs\BasicJob, new RuntimeException('Connection refused')));
        event(new QueueFailedOver('redis', new Jobs\BasicJob, new RuntimeException('Connection refused')));

        $failedOver = collect($this->records())->where('event', 'queue.failed_over')->values();

        $this->assertCount(1, $failedOver);
        $this->assertSame('warning', $failedOver[0]['level']);
        $this->assertSame([
            'event' => 'queue.failed_over',
            'connection' => 'redis',
            'job' => Jobs\BasicJob::class,
            'exception' => RuntimeException::class,
            'message' => 'Connection refused',
        ], $failedOver[0]['context']);
    }

    public function test_unknown_channel_falls_back_to_the_default_channel()
    {
        config(['horizon.log_channel' => 'missing', 'logging.default' => 'queue']);

        Queue::push(new Jobs\BasicJob);

        $this->assertSame('job.pending', $this->records()[0]['event']);
    }

    protected function recordFor(string $event): ?array
    {
        return collect($this->records())->firstWhere('event', $event);
    }

    protected function records(): array
    {
        $handler = Log::channel('queue')->getLogger()->getHandlers()[0];

        return collect($handler->getRecords())->map(fn ($record) => [
            'level' => $record->level->toPsrLogLevel(),
            'message' => $record->message,
            'event' => $record->context['event'] ?? null,
            'context' => $record->context,
        ])->all();
    }
}
