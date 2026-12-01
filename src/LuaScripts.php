<?php

namespace Laravel\Horizon;

class LuaScripts
{
    /**
     * Update the metrics for a job.
     *
     * KEYS[1] - The name of the key being updated
     * KEYS[2] - The name of the key of the metrics group
     * ARGV[1] - The runtime in milliseconds of the current job
     * ARGV[2] - The weight of the current job in the moving average runtime
     *
     * @return string
     */
    public static function updateMetrics()
    {
        return <<<'LUA'
            redis.call('hsetnx', KEYS[1], 'throughput', 0)

            redis.call('sadd', KEYS[2], KEYS[1])

            local hash = redis.call('hmget', KEYS[1], 'throughput', 'runtime')

            local throughput = hash[1] + 1
            local runtime = tonumber(ARGV[1])

            if hash[2] then
                runtime = (tonumber(ARGV[2]) * runtime) + ((1 - tonumber(ARGV[2])) * tonumber(hash[2]))
            end

            redis.call('hmset', KEYS[1], 'throughput', throughput, 'runtime', runtime)
LUA;
    }

    /**
     * Update the moving average wait of a job and its queue.
     *
     * KEYS[1] - The name of the job metrics key
     * KEYS[2] - The name of the key of the job metrics group
     * KEYS[3] - The name of the queue metrics key
     * KEYS[4] - The name of the key of the queue metrics group
     * ARGV[1] - The wait in milliseconds of the current job
     * ARGV[2] - The weight of the current job in the moving average wait
     *
     * @return string
     */
    public static function updateWaitMetrics()
    {
        return <<<'LUA'
            for i = 1, #KEYS, 2 do
                redis.call('sadd', KEYS[i + 1], KEYS[i])

                local current = redis.call('hget', KEYS[i], 'wait')
                local wait = tonumber(ARGV[1])

                if current then
                    wait = (tonumber(ARGV[2]) * wait) + ((1 - tonumber(ARGV[2])) * tonumber(current))
                end

                redis.call('hset', KEYS[i], 'wait', wait)
            end
LUA;
    }

    /**
     * Increment a counter in the metrics of a job and its queue.
     *
     * KEYS[1] - The name of the job metrics key
     * KEYS[2] - The name of the key of the job metrics group
     * KEYS[3] - The name of the queue metrics key
     * KEYS[4] - The name of the key of the queue metrics group
     * ARGV[1] - The name of the counter
     *
     * @return string
     */
    public static function incrementMetricsCounter()
    {
        return <<<'LUA'
            for i = 1, #KEYS, 2 do
                redis.call('sadd', KEYS[i + 1], KEYS[i])
                redis.call('hincrby', KEYS[i], ARGV[1], 1)
            end
LUA;
    }

    /**
     * Close the current metrics window of a job or queue.
     *
     * The window counters are added to the running totals and start over, all at once, so a
     * reader of total plus open window never counts a job twice. The moving averages carry on.
     *
     * KEYS[1] - The name of the metrics key
     *
     * @return string
     */
    public static function snapshotMetrics()
    {
        return <<<'LUA'
            local values = redis.call('hmget', KEYS[1], 'throughput', 'runtime', 'wait', 'failed', 'timed_out', 'released')
            local totals = {[1] = 'total_processed', [4] = 'total_failed', [5] = 'total_timed_out', [6] = 'total_released'}

            for index, total in pairs(totals) do
                if values[index] then
                    redis.call('hincrby', KEYS[1], total, values[index])
                end
            end

            redis.call('hdel', KEYS[1], 'throughput', 'failed', 'timed_out', 'released')

            return values
LUA;
    }

    /**
     * Register the tasks a scheduler considers on a tick.
     *
     * KEYS[1] - The name of the tasks hash
     * KEYS[2] - The name of the sorted set of the times the tasks were last seen
     * KEYS[3] - The name of the hash of the time each task was checked for missed runs until
     * ARGV[1] - The current timestamp
     * ARGV[2] - The time a newly seen task is checked for missed runs until
     * ARGV[3...] - The ID and JSON definition of each task
     *
     * @return string
     */
    public static function registerScheduledTasks()
    {
        return <<<'LUA'
            for i = 3, #ARGV, 2 do
                redis.call('hset', KEYS[1], ARGV[i], ARGV[i + 1])
                redis.call('zadd', KEYS[2], ARGV[1], ARGV[i])
                redis.call('hsetnx', KEYS[3], ARGV[i], ARGV[2])
            end
LUA;
    }

    /**
     * Merge a report into the mark a scheduled task has for a minute.
     *
     * Several schedulers may report the same minute, so the most telling report wins: a run
     * beats a skip and a failure beats a success. A run replaces a skip, while the reports of
     * a run add up. The count adds up the runs of the minute and the longest duration is kept.
     * Only the given number of newest minutes are kept.
     *
     * KEYS[1] - The name of the hash of the task's marks
     * ARGV[1] - The timestamp of the minute
     * ARGV[2] - The JSON report
     * ARGV[3] - The number of runs to add to the count
     * ARGV[4] - The number of minutes to keep
     *
     * @return string
     */
    public static function recordScheduleMark()
    {
        return <<<'LUA'
            local ranks = {missed = 0, skipped = 1, paused = 2, running = 3, no_end = 4, ran = 5, failed = 6}

            local current = redis.call('hget', KEYS[1], ARGV[1])
            local mark = current and cjson.decode(current) or {}
            local report = cjson.decode(ARGV[2])

            if (ranks[report.status] or 0) >= (ranks[mark.status] or -1) then
                if (ranks[mark.status] or -1) < ranks.running then
                    mark = {count = mark.count, duration = mark.duration}
                end

                for key, value in pairs(report) do
                    if key ~= 'duration' then
                        mark[key] = value
                    end
                end
            end

            if report.duration and (not mark.duration or report.duration > mark.duration) then
                mark.duration = report.duration
            end

            mark.count = (tonumber(mark.count) or 0) + tonumber(ARGV[3])

            redis.call('hset', KEYS[1], ARGV[1], cjson.encode(mark))

            local minutes = redis.call('hkeys', KEYS[1])
            local keep = tonumber(ARGV[4])

            if #minutes > keep then
                table.sort(minutes, function (a, b) return tonumber(a) < tonumber(b) end)

                for i = 1, #minutes - keep do
                    redis.call('hdel', KEYS[1], minutes[i])
                end
            end
LUA;
    }

    /**
     * Get the Lua script for purging recent and pending jobs off of the queue.
     *
     * KEYS[1] - The name of the recent jobs sorted set
     * KEYS[2] - The name of the pending jobs sorted set
     * ARGV[1] - The prefix of the Horizon keys
     * ARGV[2] - The name of the queue to purge
     *
     * @return string
     */
    public static function purge()
    {
        return <<<'LUA'
            local count = 0
            local cursor = ARGV[3]

            -- Iterate over the recent jobs sorted set
            local scanner = redis.call('zscan', KEYS[1], cursor)
            cursor = scanner[1]

            for i = 1, #scanner[2], 2 do
                local jobid = scanner[2][i]
                local hashkey = ARGV[1] .. jobid
                local job = redis.call('hmget', hashkey, 'status', 'queue')

                -- Delete the pending / reserved jobs in the given queue
                if((job[1] == 'reserved' or job[1] == 'pending') and job[2] == ARGV[2]) then
                    redis.call('zrem', KEYS[1], jobid)
                    redis.call('zrem', KEYS[2], jobid)
                    redis.call('del', hashkey)
                    count = count + 1
                end
            end

            return {count, cursor}
LUA;
    }
}
