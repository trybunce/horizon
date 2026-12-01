<?php

namespace Laravel\Horizon\Console;

use Illuminate\Console\Command;
use Laravel\Horizon\Locks\LockReleaser;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:release-stranded-locks')]
class ReleaseStrandedLocksCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:release-stranded-locks
                            {--dry-run : List the locks that would be released without releasing them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Release the unique and overlap locks whose job is done or no longer stored by Horizon';

    /**
     * Execute the console command.
     *
     * @param  \Laravel\Horizon\Locks\LockReleaser  $releaser
     * @return int
     */
    public function handle(LockReleaser $releaser)
    {
        if (! $releaser->index->enabled()) {
            $this->components->warn('Lock insights are disabled, so Horizon does not know which locks are held.');

            return 0;
        }

        $result = $releaser->releaseStranded($this->option('dry-run'), 'command');

        if ($result['locks']) {
            $this->table(['Kind', 'Lock Hash', 'Job', 'State'], collect($result['locks'])->map(fn ($lock) => [
                $lock['kind'], $lock['lock_hash'], $lock['job'] ?? '', $lock['state'],
            ]));
        }

        $count = $result['released'].' stranded '.str('lock')->plural($result['released']);

        $this->components->info($result['dry_run'] ? "{$count} would be released." : "{$count} released.");

        if ($result['skipped'] > 0) {
            $this->components->warn("{$result['skipped']} skipped, as their job may still be running or they were released meanwhile.");
        }

        return 0;
    }
}
