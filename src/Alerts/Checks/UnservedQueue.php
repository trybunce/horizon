<?php

namespace Laravel\Horizon\Alerts\Checks;

use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\RecordsPushedQueues;

class UnservedQueue extends Check
{
    /**
     * The number of seconds a queue counts as used after a job was last pushed to it.
     *
     * @var int
     */
    const PUSHED_WITHIN = 86400;

    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'unserved_queue';
    }

    /**
     * Get the severity of the check's alerts when the configuration does not set one.
     *
     * @return string
     */
    public function defaultSeverity()
    {
        return 'critical';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['for' => 300, 'ignore' => []];
    }

    /**
     * Get why the check can not run, if it can not.
     *
     * @return string|null
     */
    public function unavailable()
    {
        return app(JobRepository::class) instanceof RecordsPushedQueues
            ? null
            : 'The job repository does not record the queues jobs are pushed to (implement '.RecordsPushedQueues::class.').';
    }

    /**
     * Fire for each queue with waiting jobs that no supervisor of this environment serves.
     *
     * The served queues come from the configuration, not from the running fleet, so a queue
     * whose supervisor is merely down is left to the other checks.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $served = $this->fleet()->servedQueues();
        $environment = $this->fleet()->environment();

        $alerts = [];

        foreach (app(JobRepository::class)->pushedQueues($this->now() - static::PUSHED_WITHIN) as $key => $jobs) {
            [$connection, $queue] = array_pad(explode(':', $key, 2), 2, '');

            if (in_array($key, $served, true) || $this->ignored($connection, $queue)) {
                continue;
            }

            if (($waiting = $this->fleet()->ready($connection, $queue) + $this->fleet()->delayed($connection, $queue)) < 1) {
                continue;
            }

            $suggestion = $this->closest($connection, $queue, $served);

            $alerts[] = $this->alert(
                $key, "Jobs wait on {$key}, which no supervisor serves",
                "{$waiting} jobs wait on the [{$queue}] queue of the [{$connection}] connection, but no supervisor of the [{$environment}] environment works it."
                    .($suggestion ? " Did you mean [{$suggestion}]?" : ''),
                array_filter([
                    'connection' => $connection,
                    'queue' => $queue,
                    'waiting' => $waiting,
                    'jobs' => array_slice($jobs, 0, 5),
                    'environment' => $environment,
                    'suggestion' => $suggestion,
                ], fn ($value) => ! is_null($value))
            );
        }

        return $alerts;
    }

    /**
     * Determine if the given queue is ignored, by its name or "connection:queue", with * wildcards.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @return bool
     */
    protected function ignored($connection, $queue)
    {
        foreach ((array) $this->setting('ignore', []) as $pattern) {
            if (Str::is((string) $pattern, str_contains((string) $pattern, ':') ? $connection.':'.$queue : $queue)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the served queue of the same connection whose name is closest to the given one, within 2 edits.
     *
     * @param  string  $connection
     * @param  string  $queue
     * @param  array<int, string>  $served
     * @return string|null
     */
    protected function closest($connection, $queue, array $served)
    {
        return collect($served)
            ->filter(fn ($key) => str_starts_with($key, $connection.':'))
            ->map(fn ($key) => substr($key, strlen($connection) + 1))
            ->mapWithKeys(fn ($name) => [$name => levenshtein($queue, $name)])
            ->filter(fn ($distance) => $distance <= 2)
            ->sort()
            ->keys()
            ->first();
    }
}
