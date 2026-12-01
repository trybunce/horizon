<?php

namespace Laravel\Horizon\Http\Controllers;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\ScheduleRepository;
use Laravel\Horizon\Jobs\RunScheduledTask;
use Laravel\Horizon\ScheduledTask;
use Throwable;

class ScheduleController extends Controller
{
    /**
     * The queue drivers that do not hand a job to a worker.
     *
     * @var array<int, string>
     */
    protected $unqueuedDrivers = ['sync', 'deferred', 'null'];

    /**
     * The schedule repository implementation.
     *
     * @var \Laravel\Horizon\Contracts\ScheduleRepository
     */
    public $schedule;

    /**
     * Create a new controller instance.
     *
     * @param  \Laravel\Horizon\Contracts\ScheduleRepository  $schedule
     * @return void
     */
    public function __construct(ScheduleRepository $schedule)
    {
        parent::__construct();

        $this->schedule = $schedule;
    }

    /**
     * Get the scheduled tasks with their recent runs and the schedulers that report them.
     *
     * @return array
     */
    public function index()
    {
        abort_unless($this->enabled(), 404);

        $this->schedule->detectMissed();

        $paused = $this->schedule->paused();

        return [
            'tasks' => collect($this->schedule->tasks())
                ->map(fn ($task) => $this->present($task, in_array($task['id'], $paused, true)))
                ->values(),
            'hosts' => $this->schedule->hosts(),
            'last_tick' => $this->schedule->lastTick(),
            'stalled' => $this->schedule->stalled(),
        ];
    }

    /**
     * Queue a run of the given task.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $id
     * @return array|\Illuminate\Http\JsonResponse
     *
     * @throws \Throwable
     */
    public function run(Request $request, $id)
    {
        $this->ensureTaskExists($id);

        $connection = config('horizon.schedule.connection') ?: config('queue.default');

        $driver = config("queue.connections.{$connection}.driver");

        if (is_null($driver) || in_array($driver, $this->unqueuedDrivers, true)) {
            return response()->json([
                'message' => "Run now needs a queue connection a worker processes. The [{$connection}] connection does not queue jobs.",
            ], 422);
        }

        $this->schedule->queueRun($id, $run = (string) Str::uuid(), $this->requester($request));

        try {
            app(Dispatcher::class)->dispatch(
                (new RunScheduledTask($id, $run))->onConnection($connection)->onQueue(config('horizon.schedule.queue'))
            );
        } catch (Throwable $e) {
            $this->schedule->updateRun($id, $run, ['status' => 'failed', 'exception' => ScheduledTask::exception($e)]);

            throw $e;
        }

        return ['queued' => true, 'run' => $run];
    }

    /**
     * Pause the given task on every scheduler.
     *
     * @param  string  $id
     * @return array
     */
    public function pause($id)
    {
        $this->ensureTaskExists($id);

        $this->schedule->pause($id);

        return ['paused' => true];
    }

    /**
     * Resume the given task.
     *
     * @param  string  $id
     * @return array
     */
    public function resume($id)
    {
        $this->ensureTaskExists($id);

        $this->schedule->resume($id);

        return ['paused' => false];
    }

    /**
     * Present a task with its timing, last run and recent marks.
     *
     * @param  array  $task
     * @param  bool  $paused
     * @return array
     */
    protected function present(array $task, $paused)
    {
        $marks = collect($this->schedule->marks($task['id']))
            ->map(fn ($mark, $minute) => ['minute' => (int) $minute] + $mark)
            ->values();

        $runs = collect($this->schedule->runs($task['id']))->values();

        return $task + [
            'paused' => $paused,
            'next_due' => $this->nextDue($task),
            'last_run' => $this->lastRun($marks, $runs),
            'marks' => $marks,
            'runs' => $runs,
        ];
    }

    /**
     * Get the last run of a task, whether the scheduler or a request started it.
     *
     * @param  \Illuminate\Support\Collection  $marks
     * @param  \Illuminate\Support\Collection  $runs
     * @return array|null
     */
    protected function lastRun($marks, $runs)
    {
        $ran = fn ($mark) => in_array($mark['status'] ?? null, ['running', 'ran', 'failed', 'no_end'], true);

        $last = $marks->filter($ran)
            ->map(fn ($mark) => ['at' => $mark['started_at'] ?? $mark['minute']] + $mark)
            ->concat($runs->filter($ran)->map(fn ($run) => ['at' => $run['started_at'] ?? $run['queued_at'] ?? 0] + $run))
            ->sortBy('at')
            ->last();

        return $last ? array_intersect_key($last, array_flip([
            'status', 'at', 'duration', 'exit_code', 'exception', 'host', 'by', 'run',
        ])) : null;
    }

    /**
     * Get the time a task is next due.
     *
     * @param  array  $task
     * @return int|null
     */
    protected function nextDue(array $task)
    {
        try {
            return (new CronExpression($task['expression']))
                ->getNextRunDate(CarbonImmutable::now(), 0, false, $task['timezone'])
                ->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Get the name or email of the user making the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string|null
     */
    protected function requester(Request $request)
    {
        $user = $request->user();

        return $user ? ($user->name ?? $user->email ?? null) : null;
    }

    /**
     * Abort unless the schedule is recorded and the given task is registered.
     *
     * @param  string  $id
     * @return void
     */
    protected function ensureTaskExists($id)
    {
        abort_unless($this->enabled() && $this->schedule->task($id), 404);
    }

    /**
     * Determine if the schedule is recorded.
     *
     * @return bool
     */
    protected function enabled()
    {
        return (bool) config('horizon.schedule.enabled', true);
    }
}
