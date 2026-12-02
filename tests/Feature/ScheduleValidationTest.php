<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Tests\IntegrationTest;
use PHPUnit\Framework\AssertionFailedError;

class ScheduleValidationTest extends IntegrationTest
{
    public function test_a_valid_schedule_passes()
    {
        $schedule = $this->app->make(Schedule::class);

        $schedule->command('horizon:snapshot')->hourly()->timezone('Africa/Lagos');
        $schedule->command('horizon:snapshot')->daily();
        $schedule->exec('ls -la')->daily();
        $schedule->job(Jobs\BasicJob::class)->everyMinute();
        $schedule->job(new Jobs\BasicJob)->everyFiveMinutes();
        $schedule->call(fn () => null)->name('prune')->daily();
        $schedule->call(Jobs\BasicJob::class.'@handle')->daily();
        $schedule->call([new Jobs\BasicJob, 'handle'])->hourly();

        Horizon::assertScheduleIsValid();
    }

    public function test_every_problem_of_an_invalid_schedule_is_reported()
    {
        $schedule = $this->app->make(Schedule::class);

        $schedule->command('horizon:snapshot')->cron('61 * * * *');
        $schedule->command('horizon:snapshot')->hourly()->timezone('Mars/Olympus');
        $schedule->command('no-such-command --force')->hourly();
        $schedule->job('App\Jobs\MissingJob')->hourly();
        $schedule->call('App\Missing@handle')->hourly();
        $schedule->call(Jobs\BasicJob::class.'@missing')->hourly();
        $schedule->command('horizon:snapshot')->daily();
        $schedule->command('horizon:snapshot')->daily();

        $message = '';

        try {
            Horizon::assertScheduleIsValid();
        } catch (AssertionFailedError $e) {
            $message = $e->getMessage();
        }

        $this->assertStringContainsString('[php artisan horizon:snapshot] has an invalid cron expression [61 * * * *]', $message);
        $this->assertStringContainsString('[php artisan horizon:snapshot] has an invalid timezone [Mars/Olympus]', $message);
        $this->assertStringContainsString('[php artisan no-such-command --force] runs an unknown Artisan command [no-such-command]', $message);
        $this->assertStringContainsString('[App\Jobs\MissingJob] dispatches an unknown job class [App\Jobs\MissingJob]', $message);
        $this->assertStringContainsString('[App\Missing@handle] calls an unknown callback', $message);
        $this->assertStringContainsString('['.Jobs\BasicJob::class.'@missing] calls an unknown callback', $message);
        $this->assertStringContainsString('[php artisan horizon:snapshot] is scheduled 2 times', $message);
    }
}
