<?php

namespace Laravel\Horizon\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Horizon\JobMover;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:move')]
class MoveCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:move
                            {queue : The queue to move the jobs from}
                            {target : The queue to move the jobs to}
                            {--connection= : The connection of the queue, Horizon\'s default connection when omitted}
                            {--to-connection= : The connection of the target queue, the connection of the queue when omitted}
                            {--source=ready : Move the "ready" jobs, the "delayed" jobs or "both"}
                            {--class= : Only move the jobs whose class name or arguments match this search}
                            {--limit= : The most jobs to move, 1000 when omitted and up to 10000}
                            {--dry-run : Count the jobs that would be moved without moving them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Move the jobs waiting on a queue onto another queue';

    /**
     * Execute the console command.
     *
     * @param  \Laravel\Horizon\JobMover  $mover
     * @return int
     */
    public function handle(JobMover $mover)
    {
        $connection = $this->option('connection')
            ?: Arr::first((array) $this->laravel['config']->get('horizon.defaults'))['connection'] ?? 'redis';

        $toConnection = $this->option('to-connection') ?: $connection;

        [$queue, $target] = [$this->argument('queue'), $this->argument('target')];

        try {
            $result = $mover->move($connection, $queue, $toConnection, $target, [
                'source' => $this->option('source'),
                'limit' => $this->option('limit'),
                'name' => $this->option('class'),
                'dry_run' => $this->option('dry-run'),
                'origin' => 'command',
                'user' => $this->user(),
            ]);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return 1;
        }

        $this->report($result, "[{$connection}:{$queue}]", "[{$toConnection}:{$target}]");

        if (! $mover->served($toConnection, $target)) {
            $this->components->warn("No supervisor of this environment works the [{$toConnection}:{$target}] queue, so the jobs wait there until one does.");
        }

        return 0;
    }

    /**
     * Report the outcome of the move.
     *
     * @param  array  $result
     * @param  string  $from
     * @param  string  $to
     * @return void
     */
    protected function report(array $result, $from, $to)
    {
        $count = $result['moved'].' '.Str::plural('job', $result['moved']);

        if ($result['dry_run']) {
            if ($result['sample']) {
                $this->table(['ID', 'Job', 'Source'], array_map(fn ($job) => [$job['id'], $job['name'], $job['source']], $result['sample']));
            }

            $this->components->info("{$count} would be moved from {$from} to {$to}.");
        } else {
            $this->components->info("Moved {$count} from {$from} to {$to}.");
        }

        if ($result['skipped'] > 0) {
            $this->components->warn("{$result['skipped']} skipped, as they were not waiting on the queue.");
        }
    }

    /**
     * Get the name of the system user running the command, when known.
     *
     * @return string|null
     */
    protected function user()
    {
        if (! function_exists('posix_geteuid') || ! $user = posix_getpwuid(posix_geteuid())) {
            return null;
        }

        return $user['name'] ?? null;
    }
}
