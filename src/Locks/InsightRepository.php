<?php

namespace Laravel\Horizon\Locks;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Carbon;
use Laravel\Horizon\JobLogger;
use Laravel\Horizon\Repositories\UsesClusterAwarePipeline;
use Throwable;

abstract class InsightRepository
{
    use UsesClusterAwarePipeline;

    /**
     * The number of seconds writes are paused after one fails.
     *
     * @var int
     */
    const PAUSE_AFTER_FAILURE = 30;

    /**
     * The time until which writes are paused, shared by every insight repository.
     *
     * @var int
     */
    protected static $pausedUntil = 0;

    /**
     * The Redis connection instance.
     *
     * @var \Illuminate\Contracts\Redis\Factory
     */
    public $redis;

    /**
     * Create a new repository instance.
     *
     * @param  \Illuminate\Contracts\Redis\Factory  $redis
     * @return void
     */
    public function __construct(RedisFactory $redis)
    {
        $this->redis = $redis;
    }

    /**
     * Determine if lock insights are recorded.
     *
     * @return bool
     */
    public function enabled()
    {
        return (bool) config('horizon.lock_insights', true);
    }

    /**
     * Run the given write, without ever letting a failure reach the caller.
     *
     * After a failed write, nothing is written for a while so a Redis outage does not slow every dispatch.
     *
     * @param  callable  $callback
     * @return void
     */
    protected function write(callable $callback)
    {
        if (! $this->enabled() || Carbon::now()->getTimestamp() < static::$pausedUntil) {
            return;
        }

        try {
            $callback($this->connection());
        } catch (Throwable $e) {
            static::$pausedUntil = Carbon::now()->getTimestamp() + static::PAUSE_AFTER_FAILURE;

            rescue(fn () => app(JobLogger::class)->log('warning', 'Horizon could not record lock insights and paused recording them for '.static::PAUSE_AFTER_FAILURE.'s', [
                'event' => 'lock_insights.write_failed',
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]), report: false);
        }
    }

    /**
     * Resume writing right away.
     *
     * @return void
     */
    public static function resumeWrites()
    {
        static::$pausedUntil = 0;
    }

    /**
     * Get the Redis connection instance.
     *
     * @return \Illuminate\Redis\Connections\Connection
     */
    protected function connection()
    {
        return $this->redis->connection('horizon');
    }
}
