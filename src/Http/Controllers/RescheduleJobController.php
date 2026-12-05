<?php

namespace Laravel\Horizon\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Laravel\Horizon\JobRescheduler;

class RescheduleJobController extends Controller
{
    /**
     * The job rescheduler instance.
     *
     * @var \Laravel\Horizon\JobRescheduler
     */
    public $rescheduler;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\JobRescheduler  $rescheduler
     * @return void
     */
    public function __construct(JobRescheduler $rescheduler)
    {
        parent::__construct();

        $this->rescheduler = $rescheduler;
    }

    /**
     * Change the time the given delayed job runs at, from an "available_at" time or a "delay" in seconds.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request, $id)
    {
        $availableAt = $request->has('delay')
            ? JobRescheduler::timestamp($request->input('delay'), true)
            : JobRescheduler::timestamp($request->input('available_at'));

        if (is_null($availableAt)) {
            return response()->json([
                'message' => 'The time must be an ISO 8601 date and time, a UNIX timestamp or a delay in seconds.',
            ], 422);
        }

        $outcome = $this->rescheduler->reschedule($id, $availableAt, [
            'origin' => 'dashboard',
            'user' => $request->user()?->getAuthIdentifier(),
        ]);

        return match ($outcome) {
            JobRescheduler::RESCHEDULED => response()->json(['available_at' => $availableAt, 'performed' => false]),
            JobRescheduler::PERFORMED => response()->json(['available_at' => CarbonImmutable::now()->getTimestamp(), 'performed' => true]),
            JobRescheduler::MISSING => response()->json(['message' => 'The job could not be found.'], 404),
            JobRescheduler::NO_LONGER_DELAYED => response()->json(['message' => 'The job is no longer delayed.'], 409),
            default => response()->json(['message' => 'Only delayed jobs on a Redis connection can be rescheduled.'], 422),
        };
    }
}
