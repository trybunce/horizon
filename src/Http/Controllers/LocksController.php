<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Horizon\Locks\CacheLocks;
use Laravel\Horizon\Locks\LockIndex;
use Laravel\Horizon\Locks\LockReleaser;
use Laravel\Horizon\Locks\LockStats;

class LocksController extends Controller
{
    /**
     * The lock index instance.
     *
     * @var \Laravel\Horizon\Locks\LockIndex
     */
    public $index;

    /**
     * The lock statistics instance.
     *
     * @var \Laravel\Horizon\Locks\LockStats
     */
    public $stats;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Locks\LockIndex  $index
     * @param  \Laravel\Horizon\Locks\LockStats  $stats
     * @return void
     */
    public function __construct(LockIndex $index, LockStats $stats)
    {
        parent::__construct();

        $this->index = $index;
        $this->stats = $stats;
    }

    /**
     * Get the held locks, flagged locks first, and the recently skipped dispatches.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function index(Request $request)
    {
        $request->validate([
            'flagged' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        if (! $this->index->enabled()) {
            return ['enabled' => false, 'locks' => [], 'counts' => ['held' => 0, 'flagged' => 0], 'skipped' => []];
        }

        $locks = collect($this->index->inspect());

        return [
            'enabled' => true,
            'locks' => $locks->when($request->boolean('flagged'), fn ($locks) => $locks->where('flagged', true))
                ->take((int) $request->query('limit', 100))
                ->values(),
            'counts' => ['held' => $locks->count(), 'flagged' => $locks->where('flagged', true)->count()],
            'skipped' => $this->stats->recentSkipped(),
        ];
    }

    /**
     * Release a lock from the index, if the given owner still holds it.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Laravel\Horizon\Locks\LockReleaser  $releaser
     * @return \Illuminate\Http\JsonResponse|array
     */
    public function destroy(Request $request, LockReleaser $releaser)
    {
        $request->validate([
            'key' => ['required', 'string', 'max:1000'],
            'owner' => ['required', 'string', 'max:255'],
        ]);

        if (! $entry = $this->index->find($request->input('key'))) {
            return response()->json(['message' => 'The lock is not in the lock index.'], 404);
        }

        if (! in_array($entry['kind'] ?? null, ['unique', 'overlap']) || empty($entry['owner'])) {
            return response()->json(['message' => 'Only unique and overlap locks with a known owner can be released.'], 422);
        }

        if (! CacheLocks::isDefaultStore($entry['store'] ?? null)) {
            return response()->json(['message' => 'The lock is held in another cache store.'], 409);
        }

        $holder = CacheLocks::owner(CacheLocks::store(), $entry['key']);

        if ($holder === null) {
            $this->index->forget($entry['key'], $entry['owner']);

            return ['released' => false, 'reason' => 'not_held'];
        }

        if ($holder !== $request->input('owner')) {
            return response()->json(['message' => 'The lock is held by another owner.'], 409);
        }

        if (! $releaser->release($entry, $holder, 'dashboard', $request->user()?->getAuthIdentifier())) {
            return ['released' => false, 'reason' => 'not_held'];
        }

        return ['released' => true];
    }

    /**
     * Release the locks whose job is done or no longer stored by Horizon.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Laravel\Horizon\Locks\LockReleaser  $releaser
     * @return array
     */
    public function releaseStranded(Request $request, LockReleaser $releaser)
    {
        return $releaser->releaseStranded(false, 'dashboard', $request->user()?->getAuthIdentifier());
    }

    /**
     * Get the rate limits, throttles, overlap guards, skipped dispatches, and debounced jobs of the last day.
     *
     * @return array
     */
    public function limits()
    {
        $supported = class_exists('Illuminate\Queue\Events\JobDebounced');

        if (! $this->stats->enabled()) {
            return [
                'enabled' => false, 'limits' => [], 'discard_groups' => [], 'debounces' => [], 'debounce_supported' => $supported,
                'summary' => ['skipped' => 0, 'held_back' => 0, 'dropped' => 0, 'throttled_exceptions' => 0],
            ];
        }

        $totals = $this->stats->totals();

        $limits = collect($this->stats->limits($totals));
        $skipped = collect($this->stats->skippedByJob($totals));

        return [
            'enabled' => true,
            'limits' => $limits->all(),
            'discard_groups' => $skipped->all(),
            'debounces' => $this->stats->debounces($totals),
            'debounce_supported' => $supported,
            'summary' => [
                'skipped' => $skipped->sum('count'),
                'held_back' => $limits->sum('released'),
                'dropped' => $limits->sum('dropped'),
                'throttled_exceptions' => $limits->sum('exceptions'),
            ],
        ];
    }
}
