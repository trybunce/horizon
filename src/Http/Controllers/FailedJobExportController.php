<?php

namespace Laravel\Horizon\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Contracts\JobRepository;

class FailedJobExportController extends Controller
{
    /**
     * The number of jobs exported when no limit is given.
     *
     * @var int
     */
    const DEFAULT_LIMIT = 1000;

    /**
     * The largest number of jobs that may be exported at once.
     *
     * @var int
     */
    const MAX_LIMIT = 50000;

    /**
     * The columns of the export.
     *
     * @var array<int, string>
     */
    const COLUMNS = ['id', 'job', 'queue', 'connection', 'failed_at', 'exception', 'message', 'arguments', 'fingerprint'];

    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * The failure group repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\FailureGroupRepository
     */
    public $groups;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Laravel\Horizon\Contracts\FailureGroupRepository  $groups
     * @return void
     */
    public function __construct(JobRepository $jobs, FailureGroupRepository $groups)
    {
        parent::__construct();

        $this->jobs = $jobs;
        $this->groups = $groups;
    }

    /**
     * Stream the failed jobs, newest first, as a CSV or JSON file.
     *
     * The jobs may be filtered by failure group, part of the job name, queue, and the UNIX time
     * since which they failed. The raw payload is never exported, only the arguments captured
     * and masked at dispatch.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'format' => ['nullable', Rule::in(['csv', 'json'])],
            'group' => ['nullable', 'string', 'regex:/^[0-9a-f]{40}$/'],
            'job' => ['nullable', 'string', 'max:255'],
            'queue' => ['nullable', 'string', 'max:255'],
            'since' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.static::MAX_LIMIT],
        ]);

        $format = $validated['format'] ?? 'csv';

        $filters = array_filter(
            collect($validated)->only(['job', 'queue', 'since'])->all(),
            fn ($value) => $value !== null && $value !== ''
        );

        $limit = (int) ($validated['limit'] ?? static::DEFAULT_LIMIT);

        $rows = isset($validated['group'])
            ? $this->groupRows($validated['group'], $filters, $limit)
            : $this->rows($filters, $limit);

        return response()->streamDownload(
            fn () => $format === 'json' ? $this->writeJson($rows) : $this->writeCsv($rows),
            'failed-jobs-'.CarbonImmutable::now()->format('Y-m-d-His').'.'.$format,
            ['Content-Type' => $format === 'json' ? 'application/json' : 'text/csv; charset=utf-8']
        );
    }

    /**
     * Write the given rows to the output as CSV, with the arguments as JSON.
     *
     * @param  iterable<int, array>  $rows
     * @return void
     */
    protected function writeCsv($rows)
    {
        $output = fopen('php://output', 'w');

        fputcsv($output, static::COLUMNS, ',', '"', '');

        foreach ($rows as $row) {
            $row['arguments'] = is_null($row['arguments']) ? '' : json_encode($row['arguments'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            fputcsv($output, array_map(fn ($value) => $this->cell($value), array_values($row)), ',', '"', '');
        }

        fclose($output);
    }

    /**
     * Get the given value as a CSV cell that a spreadsheet does not run as a formula.
     *
     * Exception messages, queue names and arguments may come from users, so a cell starting with a
     * formula character is prefixed with a single quote.
     *
     * @param  mixed  $value
     * @return mixed
     */
    protected function cell($value)
    {
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    /**
     * Write the given rows to the output as a JSON array of objects.
     *
     * @param  iterable<int, array>  $rows
     * @return void
     */
    protected function writeJson($rows)
    {
        echo '[';

        foreach ($rows as $index => $row) {
            echo ($index > 0 ? ',' : '').json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        echo ']';
    }

    /**
     * Get the rows of the failed jobs matching the filters, newest first.
     *
     * @param  array{job?: string, queue?: string, since?: int}  $filters
     * @param  int  $limit
     * @return \Generator<int, array>
     */
    protected function rows(array $filters, $limit)
    {
        $exported = 0;
        $total = $this->jobs->totalFailed();

        // The failed job list may hold jobs that expired, so every page moves on by a full page...
        for ($offset = 0; $offset < $total; $offset += 50) {
            $jobs = $this->jobs->getFailed($offset - 1)->all();

            $failures = $this->groups->failures(array_map(fn ($job) => $job->id, $jobs));

            foreach ($jobs as $job) {
                // The jobs are listed in the order they failed, so the rest failed earlier...
                if (isset($filters['since']) && (float) $job->failed_at < $filters['since']) {
                    return;
                }

                if (! $this->matches($job, $filters)) {
                    continue;
                }

                yield $this->row($job, $failures[$job->id]);

                if (++$exported >= $limit) {
                    return;
                }
            }
        }
    }

    /**
     * Get the rows of the failed jobs of the given group matching the filters, newest first.
     *
     * @param  string  $fingerprint
     * @param  array{job?: string, queue?: string, since?: int}  $filters
     * @param  int  $limit
     * @return \Generator<int, array>
     */
    protected function groupRows($fingerprint, array $filters, $limit)
    {
        $exported = 0;

        for ($offset = 0; ! empty($ids = $this->groups->jobIds($fingerprint, $offset, 500, $filters['since'] ?? null)); $offset += 500) {
            $jobs = $this->jobs->getJobs($ids)->filter(fn ($job) => $job->status === 'failed' && $this->matches($job, $filters))->all();

            $failures = $this->groups->failures(array_map(fn ($job) => $job->id, $jobs));

            foreach ($jobs as $job) {
                yield $this->row($job, $failures[$job->id]);

                if (++$exported >= $limit) {
                    return;
                }
            }
        }
    }

    /**
     * Determine if the given job matches the job name and queue filters.
     *
     * @param  object  $job
     * @param  array{job?: string, queue?: string}  $filters
     * @return bool
     */
    protected function matches($job, array $filters)
    {
        return (! isset($filters['job']) || Str::contains((string) $job->name, $filters['job'], true)) &&
            (! isset($filters['queue']) || $job->queue === $filters['queue']);
    }

    /**
     * Get the exported row of the given failed job.
     *
     * Jobs that failed while failure groups were off have no fingerprint, so their exception's class
     * and message are read from the first line of the stored exception.
     *
     * @param  object  $job
     * @param  array{fingerprint: string|null, exception: string|null, message: string|null}  $failure
     * @return array
     */
    protected function row($job, array $failure)
    {
        if (is_null($failure['exception'])) {
            preg_match('/^([\w\\\\]+)(?:: (.*?))? in \S+:\d+$/', strtok((string) $job->exception, "\n") ?: '', $matches);

            $failure['exception'] = $matches[1] ?? null;
            $failure['message'] = $matches[2] ?? null;
        }

        return [
            'id' => $job->id,
            'job' => $job->name,
            'queue' => $job->queue,
            'connection' => $job->connection,
            'failed_at' => is_numeric($job->failed_at)
                ? CarbonImmutable::createFromTimestamp((float) $job->failed_at, 'UTC')->toIso8601String()
                : null,
            'exception' => $failure['exception'],
            'message' => $failure['message'],
            'arguments' => json_decode($job->arguments ?? 'null', true),
            'fingerprint' => $failure['fingerprint'],
        ];
    }
}
