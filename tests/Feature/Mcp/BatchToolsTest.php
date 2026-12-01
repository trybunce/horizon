<?php

namespace Laravel\Horizon\Tests\Feature\Mcp;

use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Mcp\HorizonServer;
use Laravel\Horizon\Mcp\Tools\GetBatch;
use Laravel\Horizon\Mcp\Tools\ListBatches;
use Laravel\Horizon\Tests\Feature\Jobs\ChargeCustomer;

class BatchToolsTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('queue.batching.database', 'testing');
        $this->app['config']->set('queue.batching.table', 'job_batches');
        $this->app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);

        Schema::connection('testing')->create('job_batches', static function ($table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
    }

    public function test_list_batches_shows_progress_and_can_be_searched()
    {
        $this->insertBatch('batch-1', 'Import Users', total: 10, pending: 4, failed: 1);
        $this->insertBatch('batch-2', 'Send Emails');

        $data = HorizonServer::tool(ListBatches::class)->data();

        $this->assertSame(['batch-2', 'batch-1'], array_column($data['batches'], 'id'));
        $this->assertSame([
            'id' => 'batch-1',
            'name' => 'Import Users',
            'total_jobs' => 10,
            'pending_jobs' => 4,
            'processed_jobs' => 6,
            'failed_jobs' => 1,
            'progress' => 60,
        ], collect($data['batches'][1])->only(['id', 'name', 'total_jobs', 'pending_jobs', 'processed_jobs', 'failed_jobs', 'progress'])->all());
        $this->assertArrayNotHasKey('options', $data['batches'][1]);

        $this->assertSame(['batch-1'], array_column(HorizonServer::tool(ListBatches::class, ['search' => 'Import'])->data()['batches'], 'id'));
        $this->assertSame(['batch-2'], array_column(HorizonServer::tool(ListBatches::class, ['search' => 'batch-2'])->data()['batches'], 'id'));
    }

    public function test_get_batch_includes_its_failed_jobs()
    {
        $id = Queue::push(new ChargeCustomer('INV-1', 'tok_live_123'));

        $jobs = app(JobRepository::class);
        $jobs->failed(new Exception('Card declined'), 'redis', 'default', new JobPayload($jobs->getJobs([$id])->first()->payload));

        $this->insertBatch('batch-1', 'Charge Customers', total: 2, pending: 1, failed: 1, failedJobIds: [$id]);

        $response = HorizonServer::tool(GetBatch::class, ['id' => 'batch-1']);

        $data = $response->data();

        $this->assertSame('batch-1', $data['batch']['id']);
        $this->assertSame([$id], array_column($data['failed_jobs'], 'id'));
        $this->assertSame(['invoice' => 'INV-1', 'apiToken' => '[hidden]'], $data['failed_jobs'][0]['arguments']);
        $this->assertStringStartsWith('Exception: Card declined', $data['failed_jobs'][0]['exception']);
        $this->assertStringNotContainsString('tok_live', $response->text());

        HorizonServer::tool(GetBatch::class, ['id' => 'missing'])->assertHasErrors(['Batch [missing] was not found.']);
    }

    /**
     * Insert a batch with the given counts.
     *
     * @return void
     */
    protected function insertBatch($id, $name, $total = 10, $pending = 0, $failed = 0, $failedJobIds = [])
    {
        DB::connection('testing')->table('job_batches')->insert([
            'id' => $id,
            'name' => $name,
            'total_jobs' => $total,
            'pending_jobs' => $pending,
            'failed_jobs' => $failed,
            'failed_job_ids' => json_encode($failedJobIds),
            'options' => serialize([]),
            'created_at' => time(),
            'cancelled_at' => null,
            'finished_at' => null,
        ]);
    }
}
