<?php

namespace Laravel\Horizon\Tests\Controller;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Contracts\InsightsRepository;
use Laravel\Horizon\Tests\ControllerTest;
use PHPUnit\Framework\Attributes\DataProvider;

class InsightsControllerTest extends ControllerTest
{
    const MB = 1024 * 1024;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'horizon.insights.enabled' => true,
            'horizon.trends' => ['interval' => 60, 'retention' => 3],
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1700000000));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    #[DataProvider('endpoints')]
    public function test_insights_are_not_found_when_disabled($endpoint)
    {
        config(['horizon.insights.enabled' => false]);

        $this->actingAs(new Fakes\User)->get('/horizon/api/'.$endpoint)->assertNotFound();
    }

    public static function endpoints()
    {
        return [['restarts'], ['restarts/supervisors'], ['worker-resources'], ['supervisor-insights']];
    }

    public function test_restarts_without_any_have_no_reasons()
    {
        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/restarts');

        $response->assertOk();
        $this->assertSame([1699992000, 1699995600, 1699999200], $response->json('labels'));
        $this->assertStringContainsString('"reasons":{}', $response->getContent());
    }

    public function test_restarts_are_counted_per_reason_and_bucket()
    {
        $this->sample('risa:supervisor-1', 1699992000);

        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp(1700000000));
        $insights = resolve(InsightsRepository::class);
        $insights->recordRestart('risa:supervisor-1', 'default', 'memory', 130 * self::MB, 200);
        $insights->recordRestart('risa:supervisor-1', 'default', 'memory', 120 * self::MB, 100);
        $insights->recordRestart('risa:supervisor-2', 'emails', 'crashed');

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/restarts');

        // The first bucket was sampled without restarts, the second not at all...
        $response->assertExactJson([
            'labels' => [1699992000, 1699995600, 1699999200],
            'reasons' => [
                'memory' => [0, null, 2],
                'timed_out' => [0, null, 0],
                'max_jobs' => [0, null, 0],
                'max_time' => [0, null, 0],
                'crashed' => [0, null, 1],
            ],
        ]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/restarts/supervisors');

        $response->assertExactJson([
            'labels' => [1699992000, 1699995600, 1699999200],
            'supervisors' => [
                'risa:supervisor-1' => [0, null, 2],
                'risa:supervisor-2' => [0, null, 1],
            ],
            'groups' => [
                [
                    'supervisor' => 'risa:supervisor-1',
                    'queue' => 'default',
                    'reasons' => ['memory' => 2, 'timed_out' => 0, 'max_jobs' => 0, 'max_time' => 0, 'crashed' => 0],
                    'memory' => 130 * self::MB,
                    'jobs' => 150.0,
                ],
                [
                    'supervisor' => 'risa:supervisor-2',
                    'queue' => 'emails',
                    'reasons' => ['memory' => 0, 'timed_out' => 0, 'max_jobs' => 0, 'max_time' => 0, 'crashed' => 1],
                    'memory' => null,
                    'jobs' => null,
                ],
            ],
        ]);
    }

    public function test_worker_resources_are_averaged_per_bucket()
    {
        $this->sample('risa:supervisor-1', 1699999200, ['worker_memory' => 100 * self::MB, 'worker_cpu' => 2.0, 'wall' => 10.0]);
        $this->sample('risa:supervisor-1', 1699999210, ['worker_memory' => 200 * self::MB, 'worker_cpu' => 3.0, 'wall' => 10.0]);
        $this->sample('risa:supervisor-2', 1699999220, ['worker_memory' => 50 * self::MB, 'worker_cpu' => 1.0, 'wall' => 4.0]);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/worker-resources');

        // 150MB + 50MB, and 5 / 20 + 1 / 4 cores...
        $response->assertExactJson([
            'labels' => [1699992000, 1699995600, 1699999200],
            'memory' => [null, null, 200 * self::MB],
            'cpu' => [null, null, 0.5],
            'supervisors' => [
                'risa:supervisor-1' => ['memory' => [null, null, 150 * self::MB], 'cpu' => [null, null, 0.25]],
                'risa:supervisor-2' => ['memory' => [null, null, 50 * self::MB], 'cpu' => [null, null, 0.25]],
            ],
        ]);
    }

    public function test_supervisor_insights_hold_memory_peaks_and_workers_per_queue()
    {
        $this->sample('risa:supervisor-1', 1699995600, ['memory' => 20 * self::MB, 'workers' => ['default' => 4]]);
        $this->sample('risa:supervisor-1', 1699999200, ['memory' => 30 * self::MB, 'workers' => ['default' => 2, 'emails' => 1]]);
        $this->sample('risa:supervisor-1', 1699999210, ['memory' => 25 * self::MB, 'workers' => ['default' => 4, 'emails' => 1]]);
        resolve(InsightsRepository::class)->recordMasterSample('risa', ['memory' => 15 * self::MB, 'limit' => 64 * self::MB, 'host' => 'web-1']);

        $response = $this->actingAs(new Fakes\User)->get('/horizon/api/supervisor-insights');

        $response->assertExactJson([
            'labels' => [1699992000, 1699995600, 1699999200],
            'supervisors' => [
                ['name' => 'risa:supervisor-1', 'host' => 'web-1', 'limit' => 128 * self::MB, 'memory' => [null, 20 * self::MB, 30 * self::MB]],
            ],
            'masters' => [
                ['name' => 'risa', 'host' => 'web-1', 'limit' => 64 * self::MB, 'memory' => [null, null, 15 * self::MB]],
            ],
            'workers' => [
                'default' => [null, 4.0, 3.0],
                'emails' => [null, 0.0, 1.0],
            ],
        ]);
    }

    /**
     * Record a sample of the given supervisor at the given time.
     *
     * @param  string  $supervisor
     * @param  int  $time
     * @param  array  $sample
     * @return void
     */
    protected function sample($supervisor, $time, array $sample = [])
    {
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($time));

        resolve(InsightsRepository::class)->recordSupervisorSample($supervisor, $sample + [
            'memory' => 20 * self::MB,
            'limit' => 128 * self::MB,
            'host' => 'web-1',
            'worker_memory' => null,
            'worker_cpu' => null,
            'wall' => null,
            'workers' => [],
        ]);
    }
}
