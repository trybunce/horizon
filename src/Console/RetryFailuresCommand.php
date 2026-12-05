<?php

namespace Laravel\Horizon\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\FailureFingerprint;
use Laravel\Horizon\Jobs\RetryFailureGroup;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:failures:retry')]
class RetryFailuresCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:failures:retry
                            {fingerprint : The fingerprint of the failure group}
                            {--since= : Only retry the jobs that failed since this time, e.g. "1 hour ago" or a UNIX time}
                            {--dry-run : Show how many jobs would be retried without retrying them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Retry the failed jobs of a failure group';

    /**
     * Execute the console command.
     *
     * Jobs that were retried before are skipped, as are the jobs that fail while this runs.
     *
     * @param  \Laravel\Horizon\Contracts\FailureGroupRepository  $groups
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @return int
     */
    public function handle(FailureGroupRepository $groups, JobRepository $jobs)
    {
        if (! FailureFingerprint::isValid($fingerprint = $this->argument('fingerprint'))) {
            $this->components->error('The fingerprint must be 40 lowercase hexadecimal characters.');

            return self::FAILURE;
        }

        if (is_null($group = $groups->find($fingerprint))) {
            $this->components->error('No failure group matches the given fingerprint.');

            return self::FAILURE;
        }

        if (($since = $this->since()) === false) {
            $this->components->error('The --since option must be a date or a UNIX time.');

            return self::FAILURE;
        }

        $retry = new RetryFailureGroup($fingerprint, $since, (float) CarbonImmutable::now()->format('U.u'));

        if ($this->option('dry-run')) {
            $count = iterator_count($retry->retryable($groups, $jobs));

            $this->components->info("Would retry {$count} failed ".Str::plural('job', $count)." of [{$group->job}].");

            return self::SUCCESS;
        }

        $count = $this->laravel->call([$retry, 'handle']);

        $this->components->info("Retrying {$count} failed ".Str::plural('job', $count)." of [{$group->job}].");

        return self::SUCCESS;
    }

    /**
     * Get the UNIX time of the --since option, null when it is not given, or false when it is invalid.
     *
     * @return int|false|null
     */
    protected function since()
    {
        $since = $this->option('since');

        if (is_null($since) || $since === '') {
            return null;
        }

        return is_numeric($since) ? (int) $since : strtotime($since, CarbonImmutable::now()->getTimestamp());
    }
}
