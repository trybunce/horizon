<?php

namespace Laravel\Horizon\Alerts;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\QueuePauser;
use Throwable;

class Fleet
{
    /**
     * Get the environment Horizon runs in.
     *
     * @return string|null
     */
    public function environment()
    {
        return config('horizon.env') ?? config('app.env');
    }

    /**
     * Get the master supervisors that reported in recently.
     *
     * @return array<int, object>
     */
    public function masters()
    {
        return array_values(app(MasterSupervisorRepository::class)->all());
    }

    /**
     * Get the supervisors that reported in recently.
     *
     * @return array<int, object>
     */
    public function supervisors()
    {
        return array_values(app(SupervisorRepository::class)->all());
    }

    /**
     * Get the pools of queues the running supervisors work, keyed by "connection:queues".
     *
     * A supervisor that balances its queues works each queue in a pool of its own, while one
     * that does not works all of its queues in a single pool, such as "redis:high,default".
     * A pool is paused when every supervisor working it is.
     *
     * @return array<string, array{connection: string, name: string, queues: array<int, string>, processes: int, paused: bool}>
     */
    public function pools()
    {
        $pools = [];

        foreach ($this->supervisors() as $supervisor) {
            foreach ((array) ($supervisor->processes ?? []) as $pool => $processes) {
                [$connection, $name] = array_pad(explode(':', (string) $pool, 2), 2, '');

                $pools[$pool] ??= [
                    'connection' => $connection,
                    'name' => $name,
                    'queues' => explode(',', $name),
                    'processes' => 0,
                    'paused' => true,
                ];

                $pools[$pool]['processes'] += (int) $processes;
                $pools[$pool]['paused'] = $pools[$pool]['paused'] && ($supervisor->status ?? null) === 'paused';
            }
        }

        ksort($pools);

        return $pools;
    }

    /**
     * Get every queue the running supervisors work, keyed by "connection:queue", with the pools it is in.
     *
     * @return array<string, array{connection: string, queue: string, pools: array<int, string>, paused: bool}>
     */
    public function queues()
    {
        $queues = [];

        foreach ($this->pools() as $pool) {
            foreach ($pool['queues'] as $queue) {
                $key = $pool['connection'].':'.$queue;

                $queues[$key] ??= ['connection' => $pool['connection'], 'queue' => $queue, 'pools' => [], 'paused' => true];
                $queues[$key]['pools'][] = $pool['name'];
                $queues[$key]['paused'] = $queues[$key]['paused'] && $pool['paused'];
            }
        }

        ksort($queues);

        return $queues;
    }

    /**
     * Determine if the given queue, or every queue of a comma-joined pool, is paused on its own or by pausing all.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return bool
     */
    public function queuePaused($connection, $queue)
    {
        $pauser = app(QueuePauser::class);

        return $pauser->allPaused() || $pauser->isPaused($connection, $queue);
    }

    /**
     * Get the options of the supervisors this environment's configuration deploys.
     *
     * @return array<string, \Laravel\Horizon\SupervisorOptions>
     */
    public function configuredSupervisors()
    {
        $environment = $this->environment();

        $plan = ProvisioningPlan::get(MasterSupervisor::name())->parsed;

        $supervisors = collect($plan)->first(fn ($supervisors, $name) => Str::is($name, (string) $environment)) ?? [];

        return collect($supervisors)
            ->filter(fn ($options) => $options->maxProcesses > 0)
            ->all();
    }

    /**
     * Get the queues this environment's configuration serves, as "connection:queue".
     *
     * @return array<int, string>
     */
    public function servedQueues()
    {
        return collect($this->configuredSupervisors())
            ->flatMap(fn ($options) => array_map(
                fn ($queue) => $options->connection.':'.trim($queue), explode(',', (string) $options->queue)
            ))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Get the timeout of the configured supervisors serving the given queue, the longest if several do.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return int|null
     */
    public function supervisorTimeoutFor($connection, $queue)
    {
        return collect($this->configuredSupervisors())
            ->filter(fn ($options) => $options->connection === $connection && in_array($queue, array_map('trim', explode(',', (string) $options->queue)), true))
            ->map(fn ($options) => (int) $options->timeout)
            ->max();
    }

    /**
     * Get the number of jobs ready to run on the given queue.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return int
     */
    public function ready($connection, $queue)
    {
        try {
            return (int) app(QueueFactory::class)->connection($connection)->readyNow($queue);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Get the number of delayed jobs on the given queue, when the queue can count them.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return int
     */
    public function delayed($connection, $queue)
    {
        try {
            $redis = app(QueueFactory::class)->connection($connection);

            return method_exists($redis, 'delayedCount') ? (int) $redis->delayedCount($queue) : 0;
        } catch (Throwable) {
            return 0;
        }
    }
}
