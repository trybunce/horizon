<?php

namespace Laravel\Horizon\Alerts\Checks;

use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\FailureGroupRepository;
use Laravel\Horizon\FailureFingerprint;

class FailureGroupNew extends Check
{
    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'failure_group_new';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['window' => 600, 'ignore' => []];
    }

    /**
     * Get why the check can not run, if it can not.
     *
     * @return string|null
     */
    public function unavailable()
    {
        return config('horizon.failure_groups.enabled', true)
            ? null
            : 'Failure groups are disabled (horizon.failure_groups.enabled).';
    }

    /**
     * Fire for each failure group that is new, or that came back after it was resolved, within the window.
     *
     * The jobs in the "ignore" list never fire. The message is shown with its variable parts, such
     * as emails and IDs, replaced, as notifications may go to shared channels.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $window = (int) $this->setting('window', 600);
        $ignored = (array) $this->setting('ignore', []);

        return collect(app(FailureGroupRepository::class)->openedSince($this->now() - $window))
            ->reject(fn ($group) => in_array($group->job, $ignored, true))
            ->map(function ($group) use ($window) {
                $job = class_basename($group->job);
                $exception = class_basename($group->exception);
                $message = Str::limit(FailureFingerprint::normalize($group->message), 200);

                return $this->alert(
                    $group->fingerprint,
                    $group->regressed ? "Resolved failure of {$job} is back: {$exception}" : "New failure of {$job}: {$exception}",
                    ($group->regressed
                        ? "[{$group->job}] failed again with {$group->exception} after it was resolved"
                        : "[{$group->job}] started failing with {$group->exception}")
                    ." in the last {$this->seconds($window)}, {$group->count} time(s) so far on [".implode(', ', $group->queues).']: '.$message,
                    [
                        'fingerprint' => $group->fingerprint,
                        'job' => $group->job,
                        'exception' => $group->exception,
                        'message' => $message,
                        'count' => $group->count,
                        'queues' => $group->queues,
                        'regressed' => $group->regressed,
                    ],
                    $this->dashboardUrl('failed/groups/'.$group->fingerprint)
                );
            })
            ->values()
            ->all();
    }
}
