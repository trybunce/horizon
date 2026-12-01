<?php

namespace Laravel\Horizon\Mcp\Tools;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool as BaseTool;

abstract class Tool extends BaseTool
{
    /**
     * Create a response holding the given data as JSON.
     *
     * @param  array  $data
     * @return \Laravel\Mcp\Response
     */
    protected function json(array $data)
    {
        return Response::text(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Summarize the given job without its payload.
     *
     * Only the masked arguments captured at dispatch and the attempt count are taken from the job,
     * never the payload itself, which holds the serialized job and its unique lock details.
     *
     * @param  object  $job
     * @return array
     */
    protected function jobSummary($job)
    {
        $payload = $this->payload($job);

        return [
            'id' => $job->id,
            'name' => $job->name,
            'connection' => $job->connection,
            'queue' => $job->queue,
            'status' => $job->status,
            'attempts' => $payload['attempts'] ?? null,
            'arguments' => json_decode($job->arguments ?? 'null', true),
        ] + array_filter([
            'pushed_at' => $this->time($payload['pushedAt'] ?? null),
            'reserved_at' => $this->time($job->reserved_at ?? null),
            'available_at' => $this->time($job->available_at ?? null),
            'delay_type' => $job->delay_type ?? null,
            'completed_at' => $this->time($job->completed_at ?? null),
            'failed_at' => $this->time($job->failed_at ?? null),
            'exception' => is_string($job->exception ?? null)
                ? Str::limit(Str::before($job->exception, "\n"), 300)
                : null,
        ], fn ($value) => ! is_null($value));
    }

    /**
     * Summarize the given batch without its options, which may hold serialized callbacks.
     *
     * @param  \Illuminate\Bus\Batch  $batch
     * @return array
     */
    protected function batchSummary($batch)
    {
        return [
            'id' => $batch->id,
            'name' => $batch->name,
            'total_jobs' => $batch->totalJobs,
            'pending_jobs' => $batch->pendingJobs,
            'processed_jobs' => $batch->processedJobs(),
            'failed_jobs' => $batch->failedJobs,
            'progress' => $batch->progress(),
            'created_at' => $batch->createdAt?->toIso8601String(),
            'finished_at' => $batch->finishedAt?->toIso8601String(),
            'cancelled_at' => $batch->cancelledAt?->toIso8601String(),
        ];
    }

    /**
     * Decode the payload of the given job.
     *
     * @param  object  $job
     * @return array
     */
    protected function payload($job)
    {
        return json_decode((string) ($job->payload ?? ''), true) ?: [];
    }

    /**
     * Cut the given exception or stack trace to the configured length.
     *
     * @param  string|null  $text
     * @param  bool  $full
     * @return string|null
     */
    protected function truncate($text, $full = false)
    {
        $length = (int) config('horizon.mcp.exception_length', 4000);

        return $full || $length <= 0 || ! is_string($text) ? $text : Str::limit($text, $length);
    }

    /**
     * Format the given UNIX timestamp as an ISO 8601 date.
     *
     * @param  mixed  $timestamp
     * @return string|null
     */
    protected function time($timestamp)
    {
        return is_numeric($timestamp) && $timestamp > 0
            ? CarbonImmutable::createFromTimestamp((float) $timestamp)->toIso8601String()
            : null;
    }

    /**
     * Convert the given number of bytes to megabytes.
     *
     * @param  mixed  $bytes
     * @return float|null
     */
    protected function megabytes($bytes)
    {
        return is_numeric($bytes) ? round($bytes / 1024 / 1024, 1) : null;
    }
}
