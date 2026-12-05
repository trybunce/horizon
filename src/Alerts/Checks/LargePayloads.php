<?php

namespace Laravel\Horizon\Alerts\Checks;

use Laravel\Horizon\Contracts\PayloadSizeRepository;
use Laravel\Horizon\PayloadSizes;

class LargePayloads extends Check
{
    /**
     * The number of job classes named in the alert.
     *
     * @var int
     */
    const JOBS_NAMED = 3;

    /**
     * Get the slug of the check.
     *
     * @return string
     */
    public function slug()
    {
        return 'large_payloads';
    }

    /**
     * Get the default settings of the check.
     *
     * @return array
     */
    public function defaults()
    {
        return ['threshold' => 10, 'window' => 3600];
    }

    /**
     * Get why the check can not run, if it can not.
     *
     * @return string|null
     */
    public function unavailable()
    {
        if (! PayloadSizes::enabled()) {
            return 'Payload sizes are off (horizon.payloads.enabled), so large payloads are not counted.';
        }

        return PayloadSizes::warnBytes() > 0
            ? null
            : 'No payload is large while horizon.payloads.warn_bytes is 0.';
    }

    /**
     * Fire when too many payloads over the warning size were pushed over the window.
     *
     * The alert names the job classes that pushed the most large payloads. Below a sample rate
     * of 1, only the sampled payloads are counted.
     *
     * @return array<int, \Laravel\Horizon\Alerts\Alert>
     */
    public function run()
    {
        $window = (int) $this->setting('window', 3600);
        $threshold = max(1, (int) $this->setting('threshold', 10));

        $payloads = collect(app(PayloadSizeRepository::class)->largePayloads($this->now() - $window));

        if ($payloads->count() < $threshold) {
            return [];
        }

        $jobs = $payloads->countBy('job')->sortDesc()->take(static::JOBS_NAMED);

        return [$this->alert(
            'payloads', "{$payloads->count()} large payloads were pushed",
            "{$payloads->count()} payloads over ".PayloadSizes::readable(PayloadSizes::warnBytes())." were pushed in the last {$this->seconds($window)}, the largest "
                .PayloadSizes::readable($payloads->max('bytes')).'. Large payloads fill Redis and slow down every push and pop. The jobs that pushed the most: '
                .$jobs->map(fn ($count, $job) => "{$job} ({$count})")->implode(', ').'.',
            [
                'payloads' => $payloads->count(),
                'largest' => (int) $payloads->max('bytes'),
                'warn_bytes' => PayloadSizes::warnBytes(),
                'jobs' => $jobs->keys()->all(),
                'threshold' => $threshold,
                'window' => $window,
            ],
            $this->dashboardUrl('redis')
        )];
    }
}
