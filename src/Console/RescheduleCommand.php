<?php

namespace Laravel\Horizon\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Laravel\Horizon\JobRescheduler;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:reschedule')]
class RescheduleCommand extends Command
{
    use IdentifiesSystemUser;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:reschedule
                            {id : The ID of the delayed job}
                            {when : An ISO 8601 date and time, or a number of seconds from now}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Change the time a delayed job runs at, running it now when the time has passed';

    /**
     * Execute the console command.
     *
     * @param  \Laravel\Horizon\JobRescheduler  $rescheduler
     * @return int
     */
    public function handle(JobRescheduler $rescheduler)
    {
        $id = $this->argument('id');

        if (is_null($availableAt = JobRescheduler::timestamp($this->argument('when'), true))) {
            $this->components->error('The time must be an ISO 8601 date and time or a number of seconds from now.');

            return 1;
        }

        $outcome = $rescheduler->reschedule($id, $availableAt, ['origin' => 'command', 'user' => $this->systemUser()]);

        match ($outcome) {
            JobRescheduler::RESCHEDULED => $this->components->info("The job [{$id}] will run at ".CarbonImmutable::createFromTimestamp($availableAt)->toIso8601String().'.'),
            JobRescheduler::PERFORMED => $this->components->info("The job [{$id}] was moved onto its queue to run now."),
            JobRescheduler::MISSING => $this->components->error("The job [{$id}] could not be found."),
            JobRescheduler::NO_LONGER_DELAYED => $this->components->error("The job [{$id}] is no longer delayed."),
            default => $this->components->error('Only delayed jobs on a Redis connection can be rescheduled.'),
        };

        return in_array($outcome, [JobRescheduler::RESCHEDULED, JobRescheduler::PERFORMED], true) ? 0 : 1;
    }
}
