<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\FailureFingerprint;
use Laravel\Horizon\Tests\IntegrationTest;
use RuntimeException;

class FailureGroupCommandsTest extends IntegrationTest
{
    /**
     * The time the tests start at.
     */
    const NOW = 1800000000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::createFromTimestamp(static::NOW));
    }

    public function test_failure_groups_are_listed_most_recently_seen_first()
    {
        $declined = $this->recordFailure('Card for invoice 7 was declined by the bank after three attempts and a long wait', 'job-1', 'billing');
        $this->recordFailure('Card for invoice 8 was declined by the bank after three attempts and a long wait', 'job-2', 'default');
        $this->travel(5)->minutes();
        $timeout = $this->recordFailure('Timed out', 'job-3', 'default', 'App\Jobs\RefundOrder');
        app(FailureGroupRepository::class)->resolve($timeout->hash);
        $this->travel(1)->minute();

        $this->artisan('horizon:failures')
            ->expectsTable(['Fingerprint', 'Count', 'Job', 'Exception', 'Message', 'Queues', 'Last seen', 'State'], [
                [$timeout->hash, 1, 'App\Jobs\RefundOrder', 'RuntimeException', 'Timed out', 'default', '1 minute ago', 'resolved'],
                [$declined->hash, 2, 'App\Jobs\SendInvoice', 'RuntimeException', 'Card for invoice 8 was declined by the bank after three atte...', 'billing, default', '6 minutes ago', 'open'],
            ])
            ->assertExitCode(0);
    }

    public function test_failure_groups_can_be_filtered_by_job_queue_and_state()
    {
        $declined = $this->recordFailure('Card declined', 'job-1', 'billing');
        $timeout = $this->recordFailure('Timed out', 'job-2', 'default', 'App\Jobs\RefundOrder');
        app(FailureGroupRepository::class)->resolve($timeout->hash);
        $this->travel(1)->minute();

        $headers = ['Fingerprint', 'Count', 'Job', 'Exception', 'Message', 'Queues', 'Last seen', 'State'];
        $declinedRow = [$declined->hash, 1, 'App\Jobs\SendInvoice', 'RuntimeException', 'Card declined', 'billing', '1 minute ago', 'open'];

        $this->artisan('horizon:failures', ['--job' => 'sendinvoice'])->expectsTable($headers, [$declinedRow])->assertExitCode(0);
        $this->artisan('horizon:failures', ['--queue' => 'billing'])->expectsTable($headers, [$declinedRow])->assertExitCode(0);
        $this->artisan('horizon:failures', ['--state' => 'open'])->expectsTable($headers, [$declinedRow])->assertExitCode(0);
        $this->artisan('horizon:failures', ['--state' => 'open', '--queue' => 'default'])->expectsOutputToContain('No failure groups found.')->assertExitCode(0);
        $this->artisan('horizon:failures', ['--state' => 'closed'])->expectsOutputToContain('The state must be "open" or "resolved".')->assertExitCode(1);
    }

    public function test_the_failed_jobs_of_a_group_can_be_retried()
    {
        $old = $this->failJob(new Jobs\DeclinedChargeJob(1));
        $this->travel(2)->hours();
        $recent = $this->failJob(new Jobs\DeclinedChargeJob(2));
        $retried = $this->failJob(new Jobs\DeclinedChargeJob(3));
        app(JobRepository::class)->storeRetryReference($retried, 'earlier-retry');

        $fingerprint = Redis::connection('horizon')->hget($old, 'fingerprint');

        $this->artisan('horizon:failures:retry', ['fingerprint' => $fingerprint, '--dry-run' => true])
            ->expectsOutputToContain('Would retry 2 failed jobs of ['.Jobs\DeclinedChargeJob::class.'].')
            ->assertExitCode(0);

        $this->assertSame([], $this->queued());

        $this->artisan('horizon:failures:retry', ['fingerprint' => $fingerprint, '--since' => '1 hour ago'])
            ->expectsOutputToContain('Retrying 1 failed job of ['.Jobs\DeclinedChargeJob::class.'].')
            ->assertExitCode(0);

        $this->assertSame([$recent], array_column($this->queued(), 'retry_of'));

        $this->artisan('horizon:failures:retry', ['fingerprint' => $fingerprint, '--since' => (string) (static::NOW - 1)])
            ->expectsOutputToContain('Retrying 1 failed job')
            ->assertExitCode(0);

        $this->assertEqualsCanonicalizing([$recent, $old], array_column($this->queued(), 'retry_of'));
    }

    public function test_retrying_needs_a_valid_fingerprint_of_a_group_and_time()
    {
        $id = $this->failJob(new Jobs\DeclinedChargeJob(1));

        $this->artisan('horizon:failures:retry', ['fingerprint' => 'abc'])
            ->expectsOutputToContain('The fingerprint must be 40 lowercase hexadecimal characters.')
            ->assertExitCode(1);

        $this->artisan('horizon:failures:retry', ['fingerprint' => sha1('missing')])
            ->expectsOutputToContain('No failure group matches the given fingerprint.')
            ->assertExitCode(1);

        $this->artisan('horizon:failures:retry', ['fingerprint' => Redis::connection('horizon')->hget($id, 'fingerprint'), '--since' => 'the dawn of time'])
            ->expectsOutputToContain('The --since option must be a date or a UNIX time.')
            ->assertExitCode(1);
    }

    /**
     * Push the given job onto the default queue and run it until it fails.
     *
     * @param  mixed  $job
     * @return string
     */
    protected function failJob($job)
    {
        $id = Queue::push($job);

        $this->work();

        return $id;
    }

    /**
     * Get the decoded payloads of the jobs waiting on the default queue.
     *
     * @return array<int, array>
     */
    protected function queued()
    {
        return array_map(fn ($payload) => json_decode($payload, true), Redis::connection()->lrange('queues:default', 0, -1));
    }

    /**
     * Record a failure of the given job with the given message.
     *
     * @param  string  $message
     * @param  string  $id
     * @param  string  $queue
     * @param  string  $job
     * @return \Laravel\Horizon\FailureFingerprint
     */
    protected function recordFailure($message, $id, $queue = 'default', $job = 'App\Jobs\SendInvoice')
    {
        $fingerprint = new FailureFingerprint($job, RuntimeException::class, $message, 'app/Jobs/SendInvoice.php:12');

        app(FailureGroupRepository::class)->record($fingerprint, $id, $queue);

        return $fingerprint;
    }
}
