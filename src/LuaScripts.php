<?php

namespace Laravel\Horizon;

class LuaScripts
{
    /**
     * Update the metrics for a job.
     *
     * The memory and CPU figures are optional: the peak is the maximum of the window, the
     * heap growth is summed over the window and the CPU time is a moving average.
     *
     * KEYS[1] - The name of the key being updated
     * KEYS[2] - The name of the key of the metrics group
     * ARGV[1] - The runtime in milliseconds of the current job
     * ARGV[2] - The weight of the current job in the moving averages
     * ARGV[3] - The peak memory in bytes of the worker while running the job (optional)
     * ARGV[4] - The bytes the worker's memory grew by while running the job (optional)
     * ARGV[5] - The CPU time in milliseconds of the current job (optional)
     *
     * @return string
     */
    public static function updateMetrics()
    {
        return <<<'LUA'
            redis.call('hsetnx', KEYS[1], 'throughput', 0)

            redis.call('sadd', KEYS[2], KEYS[1])

            local hash = redis.call('hmget', KEYS[1], 'throughput', 'runtime', 'peak_memory', 'cpu')

            local throughput = hash[1] + 1
            local runtime = tonumber(ARGV[1])

            if hash[2] then
                runtime = (tonumber(ARGV[2]) * runtime) + ((1 - tonumber(ARGV[2])) * tonumber(hash[2]))
            end

            redis.call('hmset', KEYS[1], 'throughput', throughput, 'runtime', runtime)

            if ARGV[3] then
                local peak = tonumber(ARGV[3])
                local cpu = tonumber(ARGV[5])

                if hash[3] and tonumber(hash[3]) > peak then
                    peak = tonumber(hash[3])
                end

                if hash[4] then
                    cpu = (tonumber(ARGV[2]) * cpu) + ((1 - tonumber(ARGV[2])) * tonumber(hash[4]))
                end

                redis.call('hmset', KEYS[1], 'peak_memory', peak, 'cpu', cpu)
                redis.call('hincrby', KEYS[1], 'heap_growth', ARGV[4])
            end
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
     * The window counters and heap growth are added to the running totals and start over, all at
     * once, so a reader of total plus open window never counts a job twice. The peak memory
     * starts over too, while the moving averages carry on.
     *
     * KEYS[1] - The name of the metrics key
     *
     * @return string
     */
    public static function snapshotMetrics()
    {
        return <<<'LUA'
            local values = redis.call('hmget', KEYS[1], 'throughput', 'runtime', 'wait', 'failed', 'timed_out', 'released', 'peak_memory', 'heap_growth', 'cpu')
            local totals = {[1] = 'total_processed', [4] = 'total_failed', [5] = 'total_timed_out', [6] = 'total_released', [8] = 'total_heap_growth'}

            for index, total in pairs(totals) do
                if values[index] then
                    redis.call('hincrby', KEYS[1], total, values[index])
                end
            end

            redis.call('hdel', KEYS[1], 'throughput', 'failed', 'timed_out', 'released', 'peak_memory', 'heap_growth')

            return values
LUA;
    }

    /**
     * Update the fields of an insights bucket and keep it for the retention period.
     *
     * Each update is three arguments: the operation ("add", "max" or "set"), the field and the value.
     *
     * KEYS[1] - The name of the bucket hash
     * ARGV[1] - The number of seconds to keep the bucket
     * ARGV[2...] - The updates
     *
     * @return string
     */
    public static function updateInsights()
    {
        return <<<'LUA'
            for i = 2, #ARGV, 3 do
                local operation, field, value = ARGV[i], ARGV[i + 1], ARGV[i + 2]

                if operation == 'max' then
                    local current = redis.call('hget', KEYS[1], field)

                    if not current or tonumber(value) > tonumber(current) then
                        redis.call('hset', KEYS[1], field, value)
                    end
                elseif operation == 'set' then
                    redis.call('hset', KEYS[1], field, value)
                else
                    redis.call('hincrbyfloat', KEYS[1], field, value)
                end
            end

            redis.call('expire', KEYS[1], ARGV[1])
LUA;
    }

    /**
     * Record the size of a pushed payload for each of its subjects, such as its job class and queue.
     *
     * A large payload is also counted and added to the sorted set of recent large payloads,
     * which keeps them for the given number of seconds, up to the given number of them. The
     * largest size of each subject ever recorded is kept without expiring.
     *
     * KEYS[1] - The name of the payload sizes hash of the current trend bucket
     * KEYS[2] - The name of the sorted set of recent large payloads
     * KEYS[3] - The name of the hash of the largest size of each subject
     * ARGV[1] - The number of seconds to keep the bucket and the large payloads
     * ARGV[2] - The size of the payload in bytes
     * ARGV[3] - The index of the payload's size class in the histogram
     * ARGV[4] - "1" when the payload is large, "0" otherwise
     * ARGV[5] - The current timestamp
     * ARGV[6] - The JSON entry of the payload in the recent large payloads
     * ARGV[7] - The most large payloads to keep
     * ARGV[8...] - The JSON encoded subjects
     *
     * @return string
     */
    public static function recordPayloadSize()
    {
        return <<<'LUA'
            local size = tonumber(ARGV[2])
            local large = ARGV[4] == '1'

            for i = 8, #ARGV do
                local subject = ARGV[i]
                local max = redis.call('hget', KEYS[1], 'max:' .. subject)

                redis.call('hincrby', KEYS[1], 'count:' .. subject, 1)
                redis.call('hincrby', KEYS[1], 'bytes:' .. subject, size)
                redis.call('hincrby', KEYS[1], 'h' .. ARGV[3] .. ':' .. subject, 1)

                if not max or size > tonumber(max) then
                    redis.call('hset', KEYS[1], 'max:' .. subject, size)
                end

                local lifetime = redis.call('hget', KEYS[3], subject)

                if not lifetime or size > tonumber(lifetime) then
                    redis.call('hset', KEYS[3], subject, size)
                end

                if large then
                    redis.call('hincrby', KEYS[1], 'large:' .. subject, 1)
                end
            end

            redis.call('expire', KEYS[1], ARGV[1])

            if large then
                redis.call('zadd', KEYS[2], ARGV[5], ARGV[6])
                redis.call('zremrangebyscore', KEYS[2], '-inf', '(' .. (tonumber(ARGV[5]) - tonumber(ARGV[1])))
                redis.call('zremrangebyrank', KEYS[2], 0, -(tonumber(ARGV[7]) + 1))
                redis.call('expire', KEYS[2], ARGV[1])
            end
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
     * Get the Lua script for pushing a job onto the front of the queue.
     *
     * KEYS[1] - The queue to push the job onto, for example: queues:foo
     * KEYS[2] - The notification list for the queue we are pushing jobs onto, for example: queues:foo:notify
     * ARGV[1] - The job payload
     *
     * @return string
     */
    public static function pushToFront()
    {
        return <<<'LUA'
            -- Push the job onto the front of the queue...
            redis.call('lpush', KEYS[1], ARGV[1])

            -- Push a notification onto the "notify" queue...
            redis.call('rpush', KEYS[2], 1)
LUA;
    }

    /**
     * Get the Lua script for purging recent and pending jobs off of the queue.
     *
     * KEYS[1] - The name of the recent jobs sorted set
     * KEYS[2] - The name of the pending jobs sorted set
     * KEYS[3] - The name of the reserved jobs sorted set
     * KEYS[4] - The name of the delayed jobs sorted set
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
                    redis.call('zrem', KEYS[3], jobid)
                    redis.call('zrem', KEYS[4], jobid)
                    redis.call('del', hashkey)
                    count = count + 1
                end
            end

            return {count, cursor}
LUA;
    }

    /**
     * Get the Lua script for removing a job that is waiting on its queue.
     *
     * KEYS[1] - The queue the job may be waiting on, for example: queues:foo
     * KEYS[2] - The delayed queue the job may be waiting on, for example: queues:foo:delayed
     * KEYS[3] - The notification list of the queue, for example: queues:foo:notify
     * ARGV[1] - The raw payload of the job
     *
     * @return string
     */
    public static function deleteWaiting()
    {
        return <<<'LUA'
            if redis.call('zrem', KEYS[2], ARGV[1]) == 1 then
                return 1
            end

            -- Remove the notification the job was pushed with, like popping it would...
            if redis.call('lrem', KEYS[1], 1, ARGV[1]) == 1 then
                redis.call('lpop', KEYS[3])

                return 1
            end

            return 0
LUA;
    }

    /**
     * Get the Lua script for moving a delayed or reserved job onto its queue right away.
     *
     * KEYS[1] - The delayed or reserved queue that holds the job, for example: queues:foo:delayed
     * KEYS[2] - The queue to move the job to, for example: queues:foo
     * KEYS[3] - The notification list of the queue, for example: queues:foo:notify
     * ARGV[1] - The raw payload of the job
     *
     * @return string
     */
    public static function performNow()
    {
        return <<<'LUA'
            if redis.call('zrem', KEYS[1], ARGV[1]) == 0 then
                return 0
            end

            redis.call('rpush', KEYS[2], ARGV[1])
            redis.call('rpush', KEYS[3], 1)

            return 1
LUA;
    }

    /**
     * Get the Lua script for moving jobs from the front of one queue onto the back of another, keeping their order.
     *
     * Given payloads, one occurrence of each payload that is still on the queue is moved instead, in
     * the given order. A notification is pushed for each moved job the way pushing a job does, and
     * one is removed from the queue the job leaves the way popping it would.
     *
     * KEYS[1] - The queue to move the jobs from, for example: queues:foo
     * KEYS[2] - The notification list of the queue to move the jobs from, for example: queues:foo:notify
     * KEYS[3] - The queue to move the jobs to, for example: queues:bar
     * KEYS[4] - The notification list of the queue to move the jobs to, for example: queues:bar:notify
     * ARGV[1] - The maximum number of jobs to move
     * ARGV[2...] - The raw payloads of the jobs to move (optional)
     *
     * @return string
     */
    public static function moveReady()
    {
        return <<<'LUA'
            local limit = tonumber(ARGV[1])
            local moved = {}

            local function move(job)
                redis.call('rpush', KEYS[3], job)
                redis.call('rpush', KEYS[4], 1)
                redis.call('lpop', KEYS[2])

                table.insert(moved, job)
            end

            if #ARGV > 1 then
                for i = 2, #ARGV do
                    if #moved >= limit then
                        break
                    end

                    if redis.call('lrem', KEYS[1], 1, ARGV[i]) == 1 then
                        move(ARGV[i])
                    end
                end
            else
                while #moved < limit do
                    local job = redis.call('lpop', KEYS[1])

                    if not job then
                        break
                    end

                    move(job)
                end
            end

            return moved
LUA;
    }

    /**
     * Get the Lua script for moving delayed jobs from one queue to another, keeping the time they become available.
     *
     * Without payloads, the jobs that become available soonest are moved. Given payloads, each one
     * that is still delayed on the queue is moved instead, in the given order.
     *
     * KEYS[1] - The delayed queue to move the jobs from, for example: queues:foo:delayed
     * KEYS[2] - The delayed queue to move the jobs to, for example: queues:bar:delayed
     * ARGV[1] - The maximum number of jobs to move
     * ARGV[2...] - The raw payloads of the jobs to move (optional)
     *
     * @return string
     */
    public static function moveDelayed()
    {
        return <<<'LUA'
            local limit = tonumber(ARGV[1])
            local moved = {}

            local function move(job, score)
                redis.call('zadd', KEYS[2], score, job)
                redis.call('zrem', KEYS[1], job)

                table.insert(moved, job)
            end

            if #ARGV > 1 then
                for i = 2, #ARGV do
                    if #moved >= limit then
                        break
                    end

                    local score = redis.call('zscore', KEYS[1], ARGV[i])

                    if score then
                        move(ARGV[i], score)
                    end
                end
            elseif limit > 0 then
                local jobs = redis.call('zrange', KEYS[1], 0, limit - 1, 'WITHSCORES')

                for i = 1, #jobs, 2 do
                    move(jobs[i], jobs[i + 1])
                end
            end

            return moved
LUA;
    }

    /**
     * Get the Lua script for changing the time a delayed job becomes available, if it is still delayed.
     *
     * KEYS[1] - The delayed queue the job is waiting on, for example: queues:foo:delayed
     * ARGV[1] - The UNIX timestamp the job becomes available at
     * ARGV[2] - The raw payload of the job
     *
     * @return string
     */
    public static function reschedule()
    {
        return <<<'LUA'
            if not redis.call('zscore', KEYS[1], ARGV[2]) then
                return 0
            end

            redis.call('zadd', KEYS[1], 'XX', ARGV[1], ARGV[2])

            return 1
LUA;
    }

    /**
     * Get the Lua script for pointing the records of moved jobs at their new queue, skipping records that expired.
     *
     * KEYS[1...] - The job record hashes
     * ARGV[1] - The name of the connection the jobs were moved to
     * ARGV[2] - The queue the jobs were moved to
     * ARGV[3] - The current timestamp
     *
     * @return string
     */
    public static function updateMovedJobs()
    {
        return <<<'LUA'
            for i = 1, #KEYS do
                if redis.call('exists', KEYS[i]) == 1 then
                    redis.call('hmset', KEYS[i], 'connection', ARGV[1], 'queue', ARGV[2], 'updated_at', ARGV[3])
                end
            end
LUA;
    }

    /**
     * Get the Lua script for marking a job that was released back onto its queue as pending.
     *
     * The payload of every attempt is different, so a job whose record holds another payload was reserved
     * by another worker since it was released, and is left alone.
     *
     * KEYS[1] - The job record hash
     * KEYS[2] - The reserved jobs sorted set
     * ARGV[1] - The job ID
     * ARGV[2] - The payload that was released
     * ARGV[3] - The current timestamp
     * ARGV[4] - The delay in seconds
     * ARGV[5] - The time the job record expires, as a UNIX timestamp
     *
     * @return string
     */
    public static function updateReleasedJob()
    {
        return <<<'LUA'
            local payload = redis.call('hget', KEYS[1], 'payload')

            if payload and payload ~= ARGV[2] then
                return 0
            end

            redis.call('zrem', KEYS[2], ARGV[1])
            redis.call('hmset', KEYS[1], 'status', 'pending', 'payload', ARGV[2], 'updated_at', ARGV[3], 'delay', ARGV[4])
            redis.call('expireat', KEYS[1], ARGV[5])

            return 1
LUA;
    }

    /**
     * Get the Lua script for marking delayed jobs that were moved onto their queue as pending.
     *
     * The payload of every attempt is different, so a job is only changed while its record still holds
     * the payload that was moved. A job another worker reserved since the move is left alone.
     *
     * KEYS[1] - The delayed jobs sorted set
     * KEYS[2...] - The job record hashes
     * ARGV[1] - The current timestamp
     * ARGV[2...] - The job IDs, then the payloads that were moved, in the order of the job record hashes
     *
     * @return string
     */
    public static function updateMigratedJobs()
    {
        return <<<'LUA'
            local count = #KEYS - 1

            for i = 1, count do
                local key = KEYS[i + 1]

                if redis.call('hget', key, 'payload') == ARGV[i + 1 + count] then
                    redis.call('zrem', KEYS[1], ARGV[i + 1])
                    redis.call('hmset', key, 'status', 'pending', 'updated_at', ARGV[1], 'delay', 0)
                end
            end
LUA;
    }

    /**
     * Get the Lua script for marking jobs whose expired reservation was put back on the queue as pending.
     *
     * A job is only changed while its record still describes the reservation that expired: it is
     * reserved, with the payload that was put back, and was not reserved again after the move.
     *
     * KEYS[1] - The reserved jobs sorted set
     * KEYS[2...] - The job record hashes
     * ARGV[1] - The time the jobs were put back on the queue
     * ARGV[2] - The current timestamp
     * ARGV[3...] - The job IDs, then the reserved payloads that were put back, in the order of the job record hashes
     *
     * @return string
     */
    public static function clearExpiredReservations()
    {
        return <<<'LUA'
            local count = #KEYS - 1
            local cleared = 0

            for i = 1, count do
                local key = KEYS[i + 1]
                local id = ARGV[i + 2]
                local score = redis.call('zscore', KEYS[1], id)

                if (not score or tonumber(score) <= tonumber(ARGV[1]))
                    and redis.call('hget', key, 'status') == 'reserved'
                    and redis.call('hget', key, 'payload') == ARGV[i + 2 + count] then
                    redis.call('zrem', KEYS[1], id)
                    redis.call('hmset', key, 'status', 'pending', 'updated_at', ARGV[2], 'delay', 0)
                    redis.call('hdel', key, 'pid', 'host')

                    cleared = cleared + 1
                end
            end

            return cleared
LUA;
    }

    /**
     * Get the Lua script for marking stale jobs in progress as pending.
     *
     * A job is only changed while it is still reserved since the given time, so a job that finished
     * or was reserved again since it was found to be stale is left alone.
     *
     * KEYS[1] - The reserved jobs sorted set
     * KEYS[2...] - The job record hashes
     * ARGV[1] - The current timestamp
     * ARGV[2...] - The job IDs, then the times the jobs were reserved, in the order of the job record hashes
     *
     * @return string
     */
    public static function clearStaleReservations()
    {
        return <<<'LUA'
            local count = #KEYS - 1
            local cleared = 0

            for i = 1, count do
                local key = KEYS[i + 1]

                if redis.call('hget', key, 'status') == 'reserved'
                    and redis.call('hget', key, 'reserved_at') == ARGV[i + 1 + count] then
                    redis.call('zrem', KEYS[1], ARGV[i + 1])
                    redis.call('hmset', key, 'status', 'pending', 'updated_at', ARGV[1])
                    redis.call('hdel', key, 'pid', 'host')

                    cleared = cleared + 1
                end
            end

            return cleared
LUA;
    }

    /**
     * Get the Lua script for adding a lock to the lock index, dropping the locks that expire soonest when it is full.
     *
     * KEYS[1] - The lock index sorted set, scored by expiry
     * KEYS[2] - The lock index entries hash
     * ARGV[1] - The cache key of the lock
     * ARGV[2] - The score of the lock
     * ARGV[3] - The JSON encoded entry
     * ARGV[4] - The maximum number of locks in the index
     *
     * @return string
     */
    public static function putLockIndexEntry()
    {
        return <<<'LUA'
            redis.call('hset', KEYS[2], ARGV[1], ARGV[3])
            redis.call('zadd', KEYS[1], ARGV[2], ARGV[1])

            local excess = redis.call('zcard', KEYS[1]) - tonumber(ARGV[4])

            if excess > 0 then
                local dropped = redis.call('zrange', KEYS[1], 0, excess - 1)

                redis.call('zremrangebyrank', KEYS[1], 0, excess - 1)
                redis.call('hdel', KEYS[2], unpack(dropped))
            end
LUA;
    }

    /**
     * Get the Lua script for removing a lock from the lock index, if it was recorded for the given owner.
     *
     * KEYS[1] - The lock index sorted set, scored by expiry
     * KEYS[2] - The lock index entries hash
     * ARGV[1] - The cache key of the lock
     * ARGV[2] - The owner of the lock, or an empty string for any owner
     *
     * @return string
     */
    public static function forgetLockIndexEntry()
    {
        return <<<'LUA'
            local entry = redis.call('hget', KEYS[2], ARGV[1])

            if not entry then
                return 0
            end

            if ARGV[2] ~= '' and cjson.decode(entry)['owner'] ~= ARGV[2] then
                return 0
            end

            redis.call('hdel', KEYS[2], ARGV[1])
            redis.call('zrem', KEYS[1], ARGV[1])

            return 1
LUA;
    }
}
