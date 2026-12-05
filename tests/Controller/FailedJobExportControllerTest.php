<?php

namespace Laravel\Horizon\Tests\Controller;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\DeclinedChargeJob;
use Laravel\Horizon\Tests\Feature\Jobs\FailingJob;
use RuntimeException;

class FailedJobExportControllerTest extends ControllerTest
{
    public function test_failed_jobs_are_exported_newest_first_as_csv_with_masked_arguments_and_without_payloads()
    {
        $declined = $this->failJob(new DeclinedChargeJob(1));
        $failing = $this->failJob(new FailingJob);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/jobs/failed/export')->assertOk();

        $this->assertStringStartsWith('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename=failed-jobs-', $response->headers->get('Content-Disposition'));

        $content = $response->streamedContent();
        $rows = $this->csv($content);

        $this->assertSame(['id', 'job', 'queue', 'connection', 'failed_at', 'exception', 'message', 'arguments', 'fingerprint'], array_shift($rows));
        $this->assertSame([$failing, $declined], array_column($rows, 0));

        $failedAt = Redis::connection('horizon')->hget($declined, 'failed_at');

        $this->assertSame([
            $declined,
            DeclinedChargeJob::class,
            'default',
            'redis',
            date('Y-m-d\TH:i:s', (int) $failedAt).'+00:00',
            'RuntimeException',
            'Card for invoice 1 was declined',
            '{"invoice":1,"apiToken":"[hidden]"}',
            Redis::connection('horizon')->hget($declined, 'fingerprint'),
        ], $rows[1]);

        $this->assertStringNotContainsString('tok_live_secret', $content);
        $this->assertStringNotContainsString('"command"', $content);
    }

    public function test_failed_jobs_can_be_exported_as_json()
    {
        $declined = $this->failJob(new DeclinedChargeJob(1));
        $failing = $this->failJob(new FailingJob);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/jobs/failed/export?format=json')->assertOk();

        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertStringEndsWith('.json', $response->headers->get('Content-Disposition'));

        $content = $response->streamedContent();
        $rows = json_decode($content, true);

        $this->assertSame([$failing, $declined], array_column($rows, 'id'));
        $this->assertSame(['id', 'job', 'queue', 'connection', 'failed_at', 'exception', 'message', 'arguments', 'fingerprint'], array_keys($rows[1]));
        $this->assertSame(['invoice' => 1, 'apiToken' => '[hidden]'], $rows[1]['arguments']);
        $this->assertSame('Job Failed', $rows[0]['message']);
        $this->assertStringNotContainsString('tok_live_secret', $content);

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/failed/export?format=xml')->assertStatus(422);
    }

    public function test_an_empty_json_export_is_an_empty_array()
    {
        $this->assertSame('[]', $this->actingAs(new Fakes\User)->get('/horizon/api/jobs/failed/export?format=json')->assertOk()->streamedContent());
    }

    public function test_jobs_failed_while_failure_groups_were_off_have_their_exception_read_from_the_stored_exception()
    {
        config(['horizon.failure_groups.enabled' => false]);

        $id = $this->failJob(new DeclinedChargeJob(1));

        $rows = $this->csv($this->actingAs(new Fakes\User)->get('/horizon/api/jobs/failed/export')->assertOk()->streamedContent());

        $this->assertSame([$id, 'RuntimeException', 'Card for invoice 1 was declined', ''], [$rows[1][0], $rows[1][5], $rows[1][6], $rows[1][8]]);
    }

    public function test_the_export_can_be_filtered_by_group_job_queue_and_time_failed()
    {
        $this->travelTo(CarbonImmutable::now()->subMinutes(5));
        $old = $this->failJob(new DeclinedChargeJob(1));
        $this->travelBack();
        $declined = $this->failJob(new DeclinedChargeJob(2));
        $billing = $this->failJob(new DeclinedChargeJob(3), 'billing');
        $failing = $this->failJob(new FailingJob);

        $fingerprint = Redis::connection('horizon')->hget($declined, 'fingerprint');

        $export = fn ($query) => array_column(array_slice($this->csv($this->actingAs(new Fakes\User)
            ->get('/horizon/api/jobs/failed/export?'.$query)
            ->assertOk()
            ->streamedContent()), 1), 0);

        $this->assertEqualsCanonicalizing([$old, $declined, $billing], $export('group='.$fingerprint));
        $this->assertEqualsCanonicalizing([$declined, $billing], $export('group='.$fingerprint.'&since='.(CarbonImmutable::now()->getTimestamp() - 60)));
        $this->assertSame([$billing], $export('group='.$fingerprint.'&queue=billing'));
        $this->assertSame([$failing], $export('job=failingjob'));
        $this->assertSame([$billing], $export('queue=billing'));
        $this->assertSame([], $export('group='.sha1('missing')));

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/failed/export?group=missing')->assertStatus(422);
    }

    public function test_the_export_since_a_time_stops_at_the_first_older_failed_job()
    {
        $old = $this->failJob(new DeclinedChargeJob(1));
        Redis::connection('horizon')->hset($old, 'failed_at', CarbonImmutable::now()->subHour()->getTimestamp());
        $recent = $this->failJob(new DeclinedChargeJob(2));

        $rows = $this->csv($this->actingAs(new Fakes\User)
            ->get('/horizon/api/jobs/failed/export?since='.(CarbonImmutable::now()->getTimestamp() - 60))
            ->assertOk()
            ->streamedContent());

        $this->assertSame([$recent], array_column(array_slice($rows, 1), 0));
    }

    public function test_csv_cells_that_a_spreadsheet_would_run_as_formulas_are_quoted()
    {
        app(JobRepository::class)->failed(new RuntimeException('=HYPERLINK("https://evil.test")'), 'redis', '@billing', new JobPayload(json_encode([
            'id' => 'job-1', 'uuid' => 'job-1', 'displayName' => '-App\Jobs\SendInvoice', 'attempts' => 1, 'data' => [],
        ])));

        $rows = $this->csv($this->actingAs(new Fakes\User)->get('/horizon/api/jobs/failed/export')->assertOk()->streamedContent());

        $this->assertSame(["'-App\Jobs\SendInvoice", "'@billing", 'redis'], array_slice($rows[1], 1, 3));
        $this->assertSame("'=HYPERLINK(\"https://evil.test\")", $rows[1][6]);

        $json = json_decode($this->actingAs(new Fakes\User)->get('/horizon/api/jobs/failed/export?format=json')->streamedContent(), true);

        $this->assertSame('=HYPERLINK("https://evil.test")', $json[0]['message']);
    }

    public function test_the_export_is_limited()
    {
        foreach (range(1, 3) as $invoice) {
            $this->failJob(new DeclinedChargeJob($invoice));
        }

        $rows = $this->csv($this->actingAs(new Fakes\User)->get('/horizon/api/jobs/failed/export?limit=2')->assertOk()->streamedContent());

        $this->assertCount(3, $rows);

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/failed/export?limit=50001')->assertStatus(422);
        $this->actingAs(new Fakes\User)->getJson('/horizon/api/jobs/failed/export?limit=0')->assertStatus(422);
    }

    /**
     * Push the given job onto the given queue and run it until it fails.
     *
     * @param  mixed  $job
     * @param  string  $queue
     * @return string
     */
    protected function failJob($job, $queue = 'default')
    {
        $id = Queue::push($job, '', $queue);

        $this->worker()->runNextJob('redis', $queue, $this->workerOptions());

        return $id;
    }

    /**
     * Parse the given CSV content into rows.
     *
     * @param  string  $content
     * @return array<int, array<int, string>>
     */
    protected function csv($content)
    {
        return array_map(fn ($line) => str_getcsv($line, ',', '"', ''), array_filter(explode("\n", trim($content))));
    }
}
