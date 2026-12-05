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
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'cursor' => ['nullable', 'integer', 'min:-1'],
            'sort' => ['nullable', Rule::in(['last_seen', 'count'])],
        ]);

        $groups = $this->groups->paginate(
            $validated['cursor'] ?? null, static::PER_PAGE + 1, $validated['sort'] ?? 'last_seen'
        );

        $page = $groups->take(static::PER_PAGE)->values();

        return [
            'groups' => $page,
            'next_cursor' => $groups->count() > static::PER_PAGE ? $page->last()->index : null,
        ];
    }
}
