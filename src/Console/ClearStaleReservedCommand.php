<?php

namespace Laravel\Horizon\Console;

use Illuminate\Console\Command;
use Laravel\Horizon\StaleReservedJobs;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:clear-stale-reserved')]
class ClearStaleReservedCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:clear-stale-reserved
                            {--dry-run : Count the stale jobs without clearing them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remove the jobs in progress whose worker is gone from the In Progress list';

    /**
     * Execute the console command.
     *
     * @param  \Laravel\Horizon\StaleReservedJobs  $stale
     * @return int
     */
    public function handle(StaleReservedJobs $stale)
    {
        $jobs = $stale->find();

        if ($this->option('dry-run')) {
            $this->components->info($this->describe($jobs->count()).' would be cleared.');

            return 0;
        }

        $this->components->info($this->describe($stale->clear($jobs)).' cleared.');

        return 0;
    }

    /**
     * Describe the given number of stale jobs.
     *
     * @param  int  $count
     * @return string
     */
    protected function describe($count)
    {
        return $count.' stale '.str('job')->plural($count);
    }
}
