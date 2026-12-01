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
            local runtime = 0

            if hash[2] then
                runtime = ((hash[1] * tonumber(hash[2])) + tonumber(ARGV[1])) / throughput
            else
                runtime = tonumber(ARGV[1])
            end

            redis.call('hmset', KEYS[1], 'throughput', throughput, 'runtime', runtime)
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
     * Get the Lua script for moving a delayed job onto its queue right away.
     *
     * KEYS[1] - The delayed queue the job is waiting on, for example: queues:foo:delayed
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
}
