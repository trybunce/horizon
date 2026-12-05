<?php

namespace Laravel\Horizon\Jobs;

use Illuminate\Support\Facades\Log;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobLogger;

class ForgetFailureGroup
{
    /**
     * The number of jobs read at once.
     *
     * @var int
     */
    const CHUNK = 500;

    /**
     * Create a new job instance.
     *
     * @param  string  $fingerprint  The fingerprint of the group.
     * @param  string  $actor  Who forgets the group, for the log.
     * @return void
     */
    public function __construct(
        public $fingerprint,
        public $actor = 'unknown',
    ) {
    }

    /**
     * Delete every failed job of the group, from Horizon and from the queue's failed job store, then the group.
     *
     * This can not be undone, so it is logged with who did it: to Horizon's log channel, or to the
     * application's default channel when Horizon has none.
     *
     * @param  \Laravel\Horizon\Contracts\FailureGroupRepository  $groups
     * @param  \Laravel\Horizon\Contracts\JobRepository  $jobs
     * @param  \Laravel\Horizon\JobLogger  $logger
     * @return int
     */
    public function handle(FailureGroupRepository $groups, JobRepository $jobs, JobLogger $logger)
    {
        if (is_null($group = $groups->find($this->fingerprint))) {
            return 0;
        }

        $forgotten = $offset = 0;

        do {
            $ids = $groups->jobIds($this->fingerprint, $offset, static::CHUNK);

            foreach ($ids as $id) {
                $deleted = $jobs->deleteFailed($id);

                if (app('queue.failer')->forget($id) || $deleted) {
                    $forgotten++;
                }
            }

            $offset += static::CHUNK;
        } while (count($ids) === static::CHUNK);

        $groups->delete($this->fingerprint);

        $context = [
            'event' => 'failure_group.forgotten',
            'fingerprint' => $this->fingerprint,
            'job' => $group->job,
            'exception' => $group->exception,
            'forgotten' => $forgotten,
            'user' => $this->actor,
        ];

        $message = "[{$this->actor}] forgot the failure group [{$this->fingerprint}] of [{$group->job}] and its {$forgotten} failed jobs";

        $logger->enabled() ? $logger->log('warning', $message, $context) : Log::warning($message, $context);

        return $forgotten;
    }
}
