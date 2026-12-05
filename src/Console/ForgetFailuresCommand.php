<?php

namespace Laravel\Horizon\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\FailureFingerprint;
use Laravel\Horizon\Jobs\ForgetFailureGroup;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:failures:forget')]
class ForgetFailuresCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:failures:forget
                            {fingerprint : The fingerprint of the failure group}
                            {--dry-run : Show how many jobs would be forgotten without forgetting them}
                            {--force : Forget the group without asking in production}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete a failure group and every one of its failed jobs';

    /**
     * Execute the console command.
     *
     * Forgetting can not be undone, so it asks for confirmation in production unless forced.
     *
     * @param  \Laravel\Horizon\Contracts\FailureGroupRepository  $groups
     * @return int
     */
    public function handle(FailureGroupRepository $groups)
    {
        if (! FailureFingerprint::isValid($fingerprint = $this->argument('fingerprint'))) {
            $this->components->error('The fingerprint must be 40 lowercase hexadecimal characters.');

            return self::FAILURE;
        }

        if (is_null($group = $groups->find($fingerprint))) {
            $this->components->error('No failure group matches the given fingerprint.');

            return self::FAILURE;
        }

        $count = $groups->countJobs($fingerprint);

        if ($this->option('dry-run')) {
            $this->components->info("Would forget {$count} failed ".Str::plural('job', $count)." of [{$group->job}].");

            return self::SUCCESS;
        }

        if ($this->laravel->environment('production') && ! $this->option('force') &&
            ! $this->confirm("Forget {$count} failed ".Str::plural('job', $count)." of [{$group->job}]? They can not be recovered.")) {
            $this->components->warn('Command cancelled.');

            return self::FAILURE;
        }

        $count = dispatch_sync(new ForgetFailureGroup($fingerprint, 'console'));

        $this->components->info("Forgot {$count} failed ".Str::plural('job', $count)." of [{$group->job}].");

        return self::SUCCESS;
    }
}
