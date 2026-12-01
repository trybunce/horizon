<?php

namespace Laravel\Horizon\Console;

use Carbon\CarbonInterval;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Horizon\Alerts\AlertManager;
use Laravel\Horizon\Alerts\AlertRepository;
use Laravel\Horizon\Alerts\ConfigurationWarnings;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:alerts')]
class AlertsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:alerts
                            {--history : Show how past alerts ended}
                            {--clear : Forget the firing alerts without sending recoveries}
                            {--end-quiet-window : End the quiet window that holds notifications back}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Show what is firing and warn about alert settings that do nothing';

    /**
     * Execute the console command.
     *
     * @param  \Laravel\Horizon\Alerts\AlertManager  $manager
     * @return int
     */
    public function handle(AlertManager $manager)
    {
        if ($this->option('clear')) {
            $cleared = $manager->clear(null, 'console');

            $this->components->info('Cleared '.$cleared.' '.Str::plural('alert', $cleared).'.');

            return self::SUCCESS;
        }

        if ($this->option('end-quiet-window')) {
            $manager->endQuietWindow();

            $this->components->info('The quiet window ended.');

            return self::SUCCESS;
        }

        if ($this->option('history')) {
            $this->history();

            return self::SUCCESS;
        }

        $this->firing($manager);

        foreach (app(ConfigurationWarnings::class)->all() as $warning) {
            $this->components->warn($warning);
        }

        return self::SUCCESS;
    }

    /**
     * Show what is firing and whether a quiet window holds notifications back.
     *
     * @param  \Laravel\Horizon\Alerts\AlertManager  $manager
     * @return void
     */
    protected function firing(AlertManager $manager)
    {
        if (! AlertManager::enabled()) {
            $this->components->warn('Horizon alerts are disabled.');
        }

        if ($quiet = $manager->quietWindow()) {
            $this->components->warn('Notifications are held back until '.Carbon::createFromTimestamp($quiet['until'])->toDateTimeString()
                .($quiet['reason'] ? ': '.$quiet['reason'] : '').'.');
        }

        $states = $manager->firing();

        if (empty($states)) {
            $this->components->info('Nothing is firing.');

            return;
        }

        $this->table(['Severity', 'Alert', 'Status', 'Since', 'Notified', 'Acknowledged by'], collect($states)->map(fn ($state) => [
            $state->alert->severity,
            $state->alert->title,
            $state->status(),
            Carbon::createFromTimestamp($state->startedAt)->diffForHumans(),
            $state->notifications,
            $state->acknowledgedBy ?? '',
        ])->values()->all());
    }

    /**
     * Show how past alerts ended, newest first.
     *
     * @return void
     */
    protected function history()
    {
        $history = app(AlertRepository::class)->history();

        if (empty($history)) {
            $this->components->info('No alert has ended yet.');

            return;
        }

        $this->table(['Started', 'Lasted', 'Severity', 'Alert', 'Ended', 'Notified'], array_map(fn ($entry) => [
            Carbon::createFromTimestamp($entry['started_at'])->toDateTimeString(),
            CarbonInterval::seconds(max(1, $entry['duration']))->cascade()->forHumans(['short' => true, 'parts' => 2]),
            $entry['severity'],
            $entry['title'],
            $entry['ended'].($entry['by'] ? ' by '.$entry['by'] : ''),
            $entry['notifications'],
        ], $history));
    }
}
