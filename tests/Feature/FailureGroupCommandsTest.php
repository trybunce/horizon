<?php

namespace Laravel\Horizon\Tests\Feature;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Contracts\FailureGroupRepository;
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
