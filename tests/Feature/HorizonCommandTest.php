<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\Tests\IntegrationTest;
use Symfony\Component\Process\Process;

class HorizonCommandTest extends IntegrationTest
{
    /**
     * The Horizon process started by the test.
     *
     * @var \Symfony\Component\Process\Process|null
     */
    protected $horizon;

    /**
     * The process that plays the Horizon that was there first.
     *
     * @var \Symfony\Component\Process\Process|null
     */
    protected $firstHorizon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->firstHorizon = new Process([PHP_BINARY, '-r', 'sleep(60);', 'horizon']);
        $this->firstHorizon->start();

        (new MasterSupervisor)->persist();
        Redis::connection('horizon')->hset('master:'.MasterSupervisor::name(), 'pid', $this->firstHorizon->getPid());
    }

    protected function tearDown(): void
    {
        $this->horizon?->stop();
        $this->firstHorizon?->stop();

        parent::tearDown();
    }

    public function test_it_warns_about_another_horizon_that_runs_on_this_machine()
    {
        $this->startHorizon();

        $pid = $this->firstHorizon->getPid();
        $warning = 'Another Horizon ['.MasterSupervisor::name()."] (process {$pid}) already runs on this machine.";

        $this->assertStringContainsString($warning, $this->horizon->getOutput());
        $this->assertStringContainsString("[kill {$pid}]", $this->horizon->getOutput());
        $this->assertStringContainsString('[kill '.$this->horizon->getPid().']', $this->horizon->getOutput());

        $this->assertStringContainsString("WARNING: {$warning}", $this->horizon->getErrorOutput());
        $this->assertStringContainsString('"event":"master.already_running"', $this->horizon->getErrorOutput());
    }

    public function test_it_starts_next_to_another_horizon_when_its_log_can_not_be_written()
    {
        $this->startHorizon(['HORIZON_LOG_CHANNEL' => 'single', 'LARAVEL_STORAGE_PATH' => '/dev/null']);

        $this->assertStringContainsString('already runs on this machine.', $this->horizon->getOutput());
        $this->assertStringContainsString('Horizon started successfully.', $this->horizon->getOutput());
    }

    public function test_it_does_not_warn_about_a_horizon_that_crashed()
    {
        $this->firstHorizon->stop();

        $this->startHorizon();

        $this->assertStringContainsString('Horizon started successfully.', $this->horizon->getOutput());
        $this->assertStringNotContainsString('Another Horizon', $this->horizon->getOutput());
        $this->assertStringNotContainsString('master.already_running', $this->horizon->getErrorOutput());
    }

    /**
     * Start Horizon in another process, and wait until it runs.
     *
     * @param  array<string, string>  $environment
     * @return void
     */
    protected function startHorizon(array $environment = [])
    {
        $this->horizon = new Process([PHP_BINARY, 'artisan', 'horizon'], dirname(__DIR__), $environment + [
            'HORIZON_LOG_CHANNEL' => 'stderr', 'REDIS_CLIENT' => config('database.redis.client'),
        ]);

        $this->horizon->start();

        $this->wait(fn () => $this->assertCount(2, app(MasterSupervisorRepository::class)->names()));
    }
}
