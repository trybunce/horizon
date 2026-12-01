<?php

namespace Laravel\Horizon\Tests\Feature\Concerns;

use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;

trait CapturesJobLogs
{
    /**
     * Send Horizon's job log to a test handler.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function captureJobLogs($app)
    {
        $app['config']->set('logging.channels.queue', [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
            'level' => 'debug',
        ]);

        $app['config']->set('horizon.log_channel', 'queue');
    }

    /**
     * Get the first logged record for the given event.
     *
     * @param  string  $event
     * @return array|null
     */
    protected function recordFor(string $event): ?array
    {
        return collect($this->records())->firstWhere('event', $event);
    }

    /**
     * Get the logged records.
     *
     * @return array
     */
    protected function records(): array
    {
        $handler = Log::channel('queue')->getLogger()->getHandlers()[0];

        return collect($handler->getRecords())->map(fn ($record) => [
            'level' => $record->level->toPsrLogLevel(),
            'message' => $record->message,
            'event' => $record->context['event'] ?? null,
            'context' => $record->context,
        ])->all();
    }
}
