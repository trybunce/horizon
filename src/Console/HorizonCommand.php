<?php

namespace Laravel\Horizon\Console;

use Illuminate\Console\Command;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\JobLogger;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\ProcessInspector;
use Laravel\Horizon\ProvisioningPlan;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon')]
class HorizonCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon {--environment= : The environment name}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Start a master supervisor in the foreground';

    /**
     * Execute the console command.
     *
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @return void
     */
    public function handle(MasterSupervisorRepository $masters)
    {
        $client = config('database.redis.client');

        if ($client === 'phpredis' && ! extension_loaded('redis')) {
            return $this->components->error('The PHP Redis extension is not installed.');
        }

        if ($client === 'predis' && ! class_exists(\Predis\Client::class)) {
            return $this->components->error('Predis client is not installed. Run: composer require predis/predis');
        }

        if ($masters->find(MasterSupervisor::name())) {
            return $this->components->warn('A master supervisor is already running on this machine.');
        }

        $environment = $this->option('environment') ?? config('horizon.env') ?? config('app.env');

        $master = (new MasterSupervisor($environment))->handleOutputUsing(function ($type, $line) {
            $this->output->write($line);
        });

        ProvisioningPlan::get(MasterSupervisor::name())->deploy($environment);

        $this->components->info('Horizon started successfully.');

        $this->warnAboutTimeoutMismatches($environment);

        $this->warnAboutOtherMasters();

        pcntl_async_signals(true);

        pcntl_signal(SIGINT, function () use ($master) {
            $this->output->writeln('');

            $this->components->info('Shutting down.');

            return $master->terminate();
        });

        $master->monitor();
    }

    /**
     * Warn about supervisors whose timeout is not below their connection's "retry_after" value.
     *
     * @param  string  $environment
     * @return void
     */
    protected function warnAboutTimeoutMismatches($environment)
    {
        foreach (ProvisioningPlan::get(MasterSupervisor::name())->timeoutMismatches($environment) as $mismatch) {
            $message = "Supervisor [{$mismatch['supervisor']}] has a timeout of {$mismatch['timeout']}s, which is not below "
                ."the retry_after of {$mismatch['retry_after']}s on the [{$mismatch['connection']}] connection. Long jobs can run twice.";

            $this->components->warn($message);

            app(JobLogger::class)->log('warning', $message, ['event' => 'supervisor.timeout_exceeds_retry_after'] + $mismatch);
        }
    }

    /**
     * Warn about other master supervisors that already run on this machine.
     *
     * @return void
     */
    protected function warnAboutOtherMasters()
    {
        $pid = getmypid();

        foreach (app(ProcessInspector::class)->otherMasters() as $master) {
            $message = "Another Horizon [{$master->name}] (process {$master->pid}) already runs on this machine. "
                .'Both start all workers, and jobs of dead workers are not put back on their queues while both run. '
                ."Stop the other one with [kill {$master->pid}], or this one with [kill {$pid}].";

            $this->components->warn($message);

            // Horizon must start, also when its log can not be written...
            rescue(fn () => app(JobLogger::class)->log('warning', $message, [
                'event' => 'master.already_running',
                'master' => $master->name,
                'master_pid' => (int) $master->pid,
                'pid' => $pid,
                'host' => MasterSupervisor::basename(),
            ]), report: false);
        }
    }
}
