<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Laravel\Horizon\Contracts\FailureGroupRepository;

class FailureGroupsController extends Controller
{
    /**
     * The number of groups per page.
     *
     * @var int
     */
    const PER_PAGE = 50;

    /**
     * The failure group repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\FailureGroupRepository
     */
    public $groups;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Contracts\FailureGroupRepository  $groups
     * @return void
     */
    public function __construct(FailureGroupRepository $groups)
    {
        parent::__construct();

        $this->groups = $groups;

        $this->middleware(function ($request, $next) {
            abort_unless(config('horizon.failure_groups.enabled', true), 404);

            return $next($request);
        });
    }

    /**
     * Get a page of the failure groups, the most recently seen or the most failed first.
     *
     * The groups may be filtered by part of the job name, a queue, a state, and the UNIX time
     * since which they were seen. Each group has its failures in ten minute buckets of the day.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'cursor' => ['nullable', 'integer', 'min:-1'],
            'sort' => ['nullable', Rule::in(['last_seen', 'count'])],
            'job' => ['nullable', 'string', 'max:255'],
            'queue' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', Rule::in(['open', 'resolved'])],
            'since' => ['nullable', 'integer', 'min:0'],
        ]);

        $filters = array_filter(
            collect($validated)->only(['job', 'queue', 'state', 'since'])->all(),
            fn ($value) => $value !== null && $value !== ''
        );

        $groups = $this->groups->paginate(
            $validated['cursor'] ?? null, static::PER_PAGE + 1, $validated['sort'] ?? 'last_seen', $filters
        );

        $page = $groups->take(static::PER_PAGE)->values();

        $sparklines = $this->groups->sparklines($page->pluck('fingerprint')->all());

        return [
            'groups' => $page->each(fn ($group) => $group->sparkline = $sparklines['counts'][$group->fingerprint]),
            'sparkline_labels' => $sparklines['labels'],
            'next_cursor' => $groups->count() > static::PER_PAGE ? $page->last()->index : null,
        ];
    }
}
