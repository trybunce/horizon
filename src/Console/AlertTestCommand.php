<?php

namespace Laravel\Horizon\Console;

use Illuminate\Console\Command;
use Laravel\Horizon\Alerts\Alert;
use Laravel\Horizon\Alerts\AlertManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:alert:test')]
class AlertTestCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:alert:test
                            {--severity=critical : The severity of the test alert, which picks its route}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send a test alert down every channel of a severity';

    /**
     * Execute the console command.
     *
     * The test alert ignores whether alerts are enabled, the "for" windows, cooldowns and quiet windows.
     *
     * @param  \Laravel\Horizon\Alerts\AlertManager  $manager
     * @return int
     */
    public function handle(AlertManager $manager)
    {
        $severity = (string) $this->option('severity');

        if (! in_array($severity, Alert::SEVERITIES, true)) {
            $this->components->error('The severity must be one of: '.implode(', ', Alert::SEVERITIES).'.');

            return self::FAILURE;
        }

        $result = $manager->sendTest($severity);

        if (empty($result['channels'])) {
            $this->components->error("No channel has a destination for [{$severity}] alerts.");

            return self::FAILURE;
        }

        if (! empty($result['sent'])) {
            $this->components->info('Sent a test alert to: '.implode(', ', $result['sent']).'.');
        }

        foreach ($result['failed'] as $channel => $exception) {
            $this->components->error("Could not send to {$channel} ({$exception}).");
        }

        return empty($result['failed']) ? self::SUCCESS : self::FAILURE;
    }
}
