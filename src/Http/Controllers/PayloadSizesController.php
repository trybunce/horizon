<?php

namespace Laravel\Horizon\Http\Controllers;

use Carbon\CarbonImmutable;
use Laravel\Horizon\Contracts\PayloadSizeRepository;
use Laravel\Horizon\PayloadSizes;

class PayloadSizesController extends Controller
{
    /**
     * The number of recent large payloads listed.
     *
     * @var int
     */
    const LARGE_PAYLOADS_LISTED = 25;

    /**
     * The payload size repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\PayloadSizeRepository
     */
    public $sizes;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Contracts\PayloadSizeRepository  $sizes
     * @return void
     */
    public function __construct(PayloadSizeRepository $sizes)
    {
        parent::__construct();

        $this->sizes = $sizes;
    }

    /**
     * Get the sizes of the payloads pushed over the trends window, per job class and per queue.
     *
     * The most recent large payloads of the window are listed too, newest first.
     *
     * @return array
     */
    public function index()
    {
        $retention = max((float) config('horizon.trends.retention', 24), 0);

        $sizes = PayloadSizes::enabled() ? $this->sizes->sizes() : ['jobs' => [], 'queues' => []];

        return [
            'enabled' => PayloadSizes::enabled(),
            'sample_rate' => PayloadSizes::sampleRate(),
            'warn_bytes' => PayloadSizes::warnBytes(),
            'window' => [
                'retention_hours' => $retention,
                'interval_minutes' => max((int) config('horizon.trends.interval', 15), 1),
            ],
            'classes' => array_keys(PayloadSizes::CLASSES),
            'jobs' => $sizes['jobs'],
            'queues' => $sizes['queues'],
            'large' => PayloadSizes::enabled() ? $this->sizes->largePayloads(
                CarbonImmutable::now()->getTimestamp() - (int) round($retention * 3600), static::LARGE_PAYLOADS_LISTED
            ) : [],
        ];
    }
}
