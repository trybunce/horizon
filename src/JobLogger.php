<?php

namespace Laravel\Horizon;

use Illuminate\Log\LogManager;

class JobLogger
{
    /**
     * The log manager instance.
     *
     * @var \Illuminate\Log\LogManager
     */
    public $logs;

    /**
     * Create a new job logger instance.
     *
     * @param  \Illuminate\Log\LogManager  $logs
     * @return void
     */
    public function __construct(LogManager $logs)
    {
        $this->logs = $logs;
    }

    /**
     * Log a job lifecycle event.
     *
     * @param  string  $level
     * @param  string  $event
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @param  string|null  $connection
     * @param  string|null  $queue
     * @param  string  $message
     * @param  array  $context
     * @return void
     */
    public function job($level, $event, JobPayload $payload, $connection, $queue, $message, array $context = [])
    {
        if (! $this->enabled()) {
            return;
        }

        $this->log($level, "[job:{$payload->id()}] {$message}", array_merge([
            'event' => $event,
            'job_id' => $payload->id(),
            'job' => $payload->displayName(),
            'connection' => $connection,
            'queue' => $queue,
        ], $context));
    }

    /**
     * Write a message to the configured log channel.
     *
     * @param  string  $level
     * @param  string  $message
     * @param  array  $context
     * @return void
     */
    public function log($level, $message, array $context = [])
    {
        if (! $this->enabled()) {
            return;
        }

        $this->channel()->log($level, $message, $context);
    }

    /**
     * Determine if job lifecycle logging is turned on.
     *
     * @return bool
     */
    public function enabled()
    {
        return filled(config('horizon.log_channel'));
    }

    /**
     * Get the configured channel, falling back to the default channel.
     *
     * @return \Psr\Log\LoggerInterface
     */
    protected function channel()
    {
        $name = config('horizon.log_channel');

        return config()->has("logging.channels.{$name}")
            ? $this->logs->channel($name)
            : $this->logs->channel();
    }
}
