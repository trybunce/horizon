<?php

namespace Laravel\Horizon\Tests\Unit;

use Illuminate\Queue\Worker;
use Laravel\Horizon\RestartReasons;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RestartReasonsTest extends TestCase
{
    protected function tearDown(): void
    {
        if (property_exists(Worker::class, 'memoryExceededExitCode')) {
            Worker::$memoryExceededExitCode = null;
        }

        if (property_exists(Worker::class, 'timedOutExitCode')) {
            Worker::$timedOutExitCode = null;
        }

        parent::tearDown();
    }

    #[DataProvider('exitCodes')]
    public function test_the_exit_code_gives_the_reason_when_the_worker_reported_nothing($exitCode, $reason)
    {
        $this->assertSame($reason, RestartReasons::classify($exitCode));
    }

    public static function exitCodes()
    {
        return [
            'memory limit' => [12, 'memory'],
            'clean exit' => [0, null],
            'error' => [1, 'crashed'],
            'killed' => [137, 'crashed'],
            'fatal error' => [255, 'crashed'],
            'unknown' => [null, 'crashed'],
        ];
    }

    #[DataProvider('reportedReasons')]
    public function test_the_reason_reported_by_the_worker_comes_first($reported, $reason)
    {
        // A timed out worker kills itself, so the exit code is that of SIGKILL...
        $this->assertSame($reason, RestartReasons::classify(137, ['status' => 1, 'reason' => $reported]));
    }

    public static function reportedReasons()
    {
        return [
            'memory' => ['memory', 'memory'],
            'timed out' => ['timed_out', 'timed_out'],
            'max jobs' => ['max_jobs', 'max_jobs'],
            'max time' => ['max_time', 'max_time'],
            'lost connection' => ['lost_connection', 'crashed'],
            'interrupted' => ['interrupted', null],
            'restart signal' => ['restart_signal', null],
            'queue empty' => ['empty', null],
            'queue empty for' => ['empty_for', null],
        ];
    }

    public function test_the_reported_status_is_used_when_laravel_reports_no_reason()
    {
        $this->assertSame('memory', RestartReasons::classify(12, ['status' => 12, 'reason' => null]));
        $this->assertSame('timed_out', RestartReasons::classify(137, ['status' => 1, 'reason' => null]));
        $this->assertNull(RestartReasons::classify(0, ['status' => 0, 'reason' => null]));
    }

    public function test_custom_exit_codes_are_recognized()
    {
        if (! property_exists(Worker::class, 'memoryExceededExitCode')) {
            $this->markTestSkipped('Laravel does not have a custom memory exit code.');
        }

        Worker::$memoryExceededExitCode = 42;

        $this->assertSame('memory', RestartReasons::classify(42));
        $this->assertSame('crashed', RestartReasons::classify(12));

        if (! property_exists(Worker::class, 'timedOutExitCode')) {
            $this->markTestSkipped('Laravel does not have a custom timeout exit code.');
        }

        Worker::$timedOutExitCode = 99;

        $this->assertSame('timed_out', RestartReasons::classify(99));
        $this->assertSame('timed_out', RestartReasons::classify(137, ['status' => 99, 'reason' => null]));
    }
}
