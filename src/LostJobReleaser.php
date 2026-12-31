<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\ListsJobsByState;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Locks\LockReleaser;

class LostJobReleaser
{
    /**
     * The job repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\JobRepository
     */
    public $jobs;

    /**
     * The master supervisor repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\MasterSupervisorRepository
     */
    public $masters;

    /**
     * The queue factory implementation.
     *
     * @var \Illuminate\Contracts\Queue\Factory
     */
    public $queues;

    /**
     * The lock releaser instance.
     *
     * @var \Laravel\Horizon\Locks\LockReleaser
     */
    public $locks;

    /**
     * The job logger instance.
     *
     * @var \Laravel\Horizon\JobLogger
     */
    public $logger;

    /**
     * Create a new lost job releaser instance.
     *
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Laravel\Horizon\Contracts\MasterSupervisorRepository  $masters
     * @param  \Illuminate\Contracts\Queue\Factory  $queues
     * @param  \Laravel\Horizon\Locks\LockReleaser  $locks
     * @param  \Laravel\Horizon\JobLogger  $logger
     * @return void
     */
    public function __construct(JobRepository $jobs, MasterSupervisorRepository $masters, QueueFactory $queues, LockReleaser $locks, JobLogger $logger)
    {
        $this->jobs = $jobs;
        $this->masters = $masters;
        $this->queues = $queues;
        $this->locks = $locks;
        $this->logger = $logger;
    }

    /**
     * Put the jobs in progress whose worker process on this machine is gone back on their queues.
     *
     * A worker that is killed never reports back, so its job would stay reserved until the "retry_after"
     * of its connection runs out. The lost run still counts as an attempt.
     *
     * @return int
     */
    public function release()
    {
        $lost = $this->lostJobs();

        if ($lost->isEmpty()) {
            return 0;
        }

        $this->releaseOverlapLocks($lost);

        // One job that can not be put back, like when its Redis server is down, must not stop the others...
        return $lost->filter(fn ($job) => rescue(fn () => $this->putBack($job), false))->count();
    }

    /**
     * Get the jobs in progress whose worker process on this machine is gone.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    protected function lostJobs()
    {
        $lost = collect();

        $host = MasterSupervisor::basename();

        if (! $this->jobs instanceof ListsJobsByState || $this->isShared($host)) {
            return $lost;
        }

        $afterIndex = -1;

        do {
            $page = $this->jobs->getReserved($afterIndex);

            $lost = $lost->merge($page->filter(fn ($job) => $this->isLost($job, $host)));

            $afterIndex = $page->last()->index ?? null;
        } while ($page->count() >= 50 && ! is_null($afterIndex));

        return $lost->values();
    }

    /**
     * Determine if more than one running master supervisor uses the given host name.
     *
     * They may be in separate containers, where one can not see the worker processes of the other.
     *
     * @param  string  $host
     * @return bool
     */
    protected function isShared($host)
    {
        return collect($this->masters->names())
            ->filter(fn ($name) => Str::beforeLast($name, '-') === $host)
            ->count() > 1;
    }

    /**
     * Determine if the worker process of the given job in progress ran on the given host and is gone.
     *
     * @param  object  $job
     * @param  string  $host
     * @return bool
     */
    protected function isLost($job, $host)
    {
        return $job->status === 'reserved'
            && ($job->host ?? null) === $host
            && (config('queue.connections')[$job->connection]['driver'] ?? null) === 'redis'
            && $this->processIsGone((int) ($job->pid ?? 0));
    }

    /**
     * Determine if there is no process with the given ID on this machine.
     *
     * @param  int  $pid
     * @return bool
     */
    protected function processIsGone($pid)
    {
        // Any other error, like a missing permission, means that the process does exist...
        return $pid > 1 && ! posix_kill($pid, 0) && posix_get_last_error() === PCNTL_ESRCH;
    }

    /**
     * Release the overlap locks the given jobs still hold, so they do not block their own next run.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $jobs
     * @return void
     */
    protected function releaseOverlapLocks(Collection $jobs)
    {
        $ids = $jobs->pluck('id')->all();

        foreach ($this->locks->index->inspect() as $lock) {
            if (($lock['kind'] ?? null) === 'overlap' && in_array($lock['job_id'] ?? null, $ids, true)) {
                $this->locks->release($lock, $lock['owner'], 'master supervisor');
            }
        }
    }

    /**
     * Put the given job back on its queue, unless its queue no longer holds it as reserved.
     *
     * @param  object  $job
     * @return bool
     */
    protected function putBack($job)
    {
        $queue = $this->queues->connection($job->connection);

        if (! $queue instanceof RedisQueue || ! $queue->releaseReserved($job->queue, (string) $job->payload)) {
            return false;
        }

        $payload = new JobPayload($job->payload);

        // Count the worker first, as the next one may pick up the job right away and fail it if it lost too many...
        if (! $this->timedOut($job, $payload) && method_exists($this->jobs, 'countLostWorker')) {
            $this->jobs->countLostWorker($job->id);
        }

        if (method_exists($this->jobs, 'clearReserved')) {
            $this->jobs->clearReserved([$job]);
        }

        $this->recordLostWorker($job, $payload);

        return true;
    }

    /**
     * Determine if the lost run timed out, which was already kept as its cause before its worker was killed.
     *
     * Without previous attempts to look at ("attempt_exceptions" is 0), a timeout looks like any other dead worker.
     *
     * @param  object  $job
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return bool
     */
    protected function timedOut($job, JobPayload $payload)
    {
        return collect(json_decode($job->previous_attempts ?? '[]', true))
            ->contains('attempt', $payload->decoded['attempts'] ?? null);
    }

    /**
     * Log that the worker of the given job died, and keep it as a previous attempt of the job.
     *
     * @param  object  $job
     * @param  \Laravel\Horizon\JobPayload  $payload
     * @return void
     */
    protected function recordLostWorker($job, JobPayload $payload)
    {
        $attempt = $payload->decoded['attempts'] ?? null;

        $this->logger->job(
            'warning', 'job.worker_lost', $payload, $job->connection, $job->queue,
            "lost its worker (process {$job->pid} on [{$job->host}]) and was put back on [{$job->queue}]",
            ['pid' => (int) $job->pid, 'host' => $job->host, 'attempt' => $attempt]
        );

        $limit = (int) config('horizon.attempt_exceptions', 1);

        if ($limit < 1 || ! method_exists($this->jobs, 'recordAttempt') || $this->timedOut($job, $payload)) {
            return;
        }

        $this->jobs->recordAttempt($job->id, [
            'attempt' => $attempt,
            'type' => 'worker_lost',
            'class' => 'WorkerLost',
            'message' => "The worker (process {$job->pid} on {$job->host}) died while it ran this job.",
            'trace' => null,
            'at' => str_replace(',', '.', microtime(true)),
        ], $limit);
    }
}
