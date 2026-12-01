<?php

namespace Laravel\Horizon\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Laravel\Horizon\Alerts\AlertManager;
use Laravel\Horizon\Alerts\AlertRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:check')]
class CheckCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:check';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Run the alert checks, including horizon_down, and fail while any check is unhappy';

    /**
     * Execute the console command.
     *
     * Schedule it every minute. It runs every check, including horizon_down, which the fleet can
     * not run itself, sends what is due, and exits non-zero while any alert is pending, held or
     * sent, or a check failed, so it may also serve as a health probe.
     *
     * @param  \Laravel\Horizon\Alerts\AlertManager  $manager
     * @return int
     */
    public function handle(AlertManager $manager)
    {
        if (! AlertManager::enabled()) {
            $this->components->warn('Horizon alerts are disabled.');

            return self::SUCCESS;
        }

        $results = $this->runChecks($manager);

        $errors = collect($results)->pluck('error', 'check')->filter();

        $alerts = collect($results)->flatMap(fn ($result) => $result['alerts'])
            ->reject(fn ($state) => $state->status() === 'resolving');

        foreach ($errors as $check => $error) {
            $this->components->error("[{$check}] {$error}");
        }

        if ($alerts->isNotEmpty()) {
            $this->table(['Severity', 'Alert', 'Status', 'Since'], $alerts->map(fn ($state) => [
                $state->alert->severity,
                $state->alert->title,
                $state->status(),
                Carbon::createFromTimestamp($state->startedAt)->diffForHumans(),
            ])->values()->all());
        }

        if ($errors->isEmpty() && $alerts->isEmpty()) {
            $this->components->info('All checks are happy.');

            return self::SUCCESS;
        }

        return self::FAILURE;
    }

    /**
     * Run the checks, waiting a little while another process runs them.
     *
     * If the other process keeps running them, what it stored is reported instead.
     *
     * @param  \Laravel\Horizon\Alerts\AlertManager  $manager
     * @return array<int, array{check: string, alerts: array, error: string|null}>
     */
    protected function runChecks(AlertManager $manager)
    {
        for ($attempt = 1; $attempt <= 15; $attempt++) {
            if (! is_null($results = $manager->run(outsideFleet: true))) {
                return collect($results)->map(fn ($result, $check) => ['check' => $check] + $result)->values()->all();
            }

            sleep(1);
        }

        $states = collect($manager->firing())->groupBy(fn ($state) => $state->alert->check);

        return collect(app(AlertRepository::class)->checkStatuses())
            ->map(fn ($status, $check) => ['check' => $check, 'alerts' => $states->get($check, collect())->all(), 'error' => $status['error'] ?? null])
            ->values()
            ->all();
    }
}
