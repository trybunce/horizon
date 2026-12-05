<?php

namespace Laravel\Horizon\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Contracts\JobRepository;

class RetryFailureGroup implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * The number of jobs read at once.
     *
     * @var int
     */
    const CHUNK = 100;

    /**
     * Create a new job instance.
     *
     * @param  string  $fingerprint  The fingerprint of the group.
     * @param  int|float|null  $since  Only retry the jobs that failed at or after this UNIX time.
     * @param  int|float|null  $until  Only retry the jobs that failed at or before this UNIX time.
     * @return void
     */
    public function __construct(
        public $fingerprint,
        public $since = null,
        public $until = null,
    ) {
    }

    /**
     * Retry the failed jobs of the group, a chunk at a time.
     *
     * @param  \Laravel\Horizon\Contracts\FailureGroupRepository  $groups
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @return int
     */
    public function handle(FailureGroupRepository $groups, JobRepository $jobs)
    {
        $retried = 0;

        foreach ($this->retryable($groups, $jobs) as $id) {
            dispatch(new RetryFailedJob($id));

            $retried++;
        }

        return $retried;
    }

    /**
     * Get the IDs of the group's jobs that are still failed and were never retried, newest first.
     *
     * A job that was retried is skipped: its retry is a job of its own, which is in the group
     * when it failed the same way. Retrying the group twice does not run a job twice.
     *
     * @param  \Laravel\Horizon\Contracts\FailureGroupRepository  $groups
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @return \Generator<int, string>
     */
    public function retryable(FailureGroupRepository $groups, JobRepository $jobs)
    {
        $offset = 0;

        do {
            $ids = $groups->jobIds($this->fingerprint, $offset, static::CHUNK, $this->since, $this->until);

            foreach ($jobs->getJobs($ids) as $job) {
                if ($job->status === 'failed' && empty(json_decode($job->retried_by ?? '[]', true))) {
                    yield $job->id;
                }
            }

            $offset += static::CHUNK;
        } while (count($ids) === static::CHUNK);
    }
}
