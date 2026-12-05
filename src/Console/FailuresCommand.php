<?php

namespace Laravel\Horizon\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:failures')]
class FailuresCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:failures
                            {--job= : Only list the groups of jobs whose name contains this}
                            {--queue= : Only list the groups that failed on this queue}
                            {--state= : Only list the "open" or "resolved" groups}
                            {--limit=50 : The number of groups to list}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'List the groups of failed jobs that failed the same way, most recently seen first';

    /**
     * Execute the console command.
     *
     * @param  \Laravel\Horizon\Contracts\FailureGroupRepository  $groups
     * @return int
     */
    public function handle(FailureGroupRepository $groups)
    {
        if (! is_null($state = $this->option('state')) && ! in_array($state, ['open', 'resolved'], true)) {
            $this->components->error('The state must be "open" or "resolved".');

            return self::FAILURE;
        }

        if (! config('horizon.failure_groups.enabled', true)) {
            $this->components->warn('Failure groups are disabled, so new failures are not grouped.');
        }

        $filters = array_filter([
            'job' => $this->option('job'),
            'queue' => $this->option('queue'),
            'state' => $state,
        ], fn ($value) => is_string($value) && $value !== '');

        $list = $groups->paginate(null, max(1, (int) $this->option('limit')), 'last_seen', $filters);

        if ($list->isEmpty()) {
            $this->components->info('No failure groups found.');

            return self::SUCCESS;
        }

        $this->table(
            ['Fingerprint', 'Count', 'Job', 'Exception', 'Message', 'Queues', 'Last seen', 'State'],
            $list->map(fn ($group) => [
                $group->fingerprint,
                $group->count,
                $group->job,
                class_basename($group->exception),
                Str::limit(Str::squish($group->message), 60),
                implode(', ', $group->queues),
                Carbon::createFromTimestamp($group->last_seen)->diffForHumans(),
                $group->state.($group->regressed ? ' (regressed)' : ''),
            ])->all()
        );

        return self::SUCCESS;
    }
}
