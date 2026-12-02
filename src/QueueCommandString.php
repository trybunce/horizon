<?php

namespace Laravel\Horizon;

class QueueCommandString
{
    /**
     * Get the additional option string for the worker command.
     *
     * @param  \Laravel\Horizon\SupervisorOptions  $options
     * @return string
     */
    public static function toWorkerOptionsString(SupervisorOptions $options)
    {
        return sprintf('--name=%s --supervisor=%s %s',
            $options->workersName,
            $options->name,
            static::toOptionsString($options)
        );
    }

    /**
     * Get the additional option string for the supervisor command.
     *
     * @param  \Laravel\Horizon\SupervisorOptions  $options
     * @return string
     */
    public static function toSupervisorOptionsString(SupervisorOptions $options)
    {
        return sprintf('--workers-name=%s --balance=%s --max-processes=%s --min-processes=%s --nice=%s --balance-cooldown=%s --balance-max-shift=%s --parent-id=%s --auto-scaling-strategy=%s %s',
            $options->workersName,
            $options->balance,
            $options->maxProcesses,
            $options->minProcesses,
            $options->nice,
            $options->balanceCooldown,
            $options->balanceMaxShift,
            $options->parentId,
            $options->autoScalingStrategy,
            static::toOptionsString($options)
        );
    }

    /**
     * Get the additional option string for the command.
     *
     * A memory limit with a unit, such as "1G", is passed on in megabytes as the worker reads it.
     *
     * @param  \Laravel\Horizon\SupervisorOptions  $options
     * @param  bool  $paused
     * @return string
     */
    public static function toOptionsString(SupervisorOptions $options, $paused = false)
    {
        $string = sprintf('--backoff=%s --max-time=%s --max-jobs=%s --memory=%s --queue="%s" --sleep=%s --timeout=%s --tries=%s --rest=%s',
            $options->backoff, $options->maxTime, $options->maxJobs, MemoryLimit::forWorker($options->memory),
            $options->queue, $options->sleep, $options->timeout, $options->maxTries, $options->rest
        );

        if (! empty($options->queueWeights)) {
            $weights = collect($options->queueWeights)
                ->map(fn ($weight, $queue) => "{$queue}:{$weight}")
                ->implode(',');

            $string .= " --weights=\"{$weights}\"";
        }

        if ($options->force) {
            $string .= ' --force';
        }

        if ($options->json) {
            $string .= ' --json';
        }

        if ($paused) {
            $string .= ' --paused';
        }

        return $string;
    }

    /**
     * Parse a "--weights" option string such as "high:3,default:2" into queue weights.
     *
     * @param  string|null  $weights
     * @return array<string, int>
     */
    public static function parseWeights($weights)
    {
        return collect(explode(',', (string) $weights))
            ->filter(fn ($pair) => str_contains($pair, ':'))
            ->mapWithKeys(function ($pair) {
                // Queue names may contain colons, so the weight follows the last one...
                $separator = strrpos($pair, ':');

                return [substr($pair, 0, $separator) => (int) substr($pair, $separator + 1)];
            })
            ->all();
    }
}
