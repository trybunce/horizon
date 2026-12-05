<?php

namespace Laravel\Horizon\Tests\Feature\Concerns;

use Illuminate\Support\Facades\Redis;

trait SwitchesRedisClients
{
    /**
     * Get the Redis clients to run a test with.
     *
     * @return array<string, array{0: string}>
     */
    public static function redisClients()
    {
        return ['predis' => ['predis'], 'phpredis' => ['phpredis']];
    }

    /**
     * Make every Redis connection use the given client from now on.
     *
     * @param  string  $client
     * @return void
     */
    protected function useRedisClient($client)
    {
        if ($client === 'phpredis' && ! extension_loaded('redis')) {
            $this->markTestSkipped('The redis extension is required.');
        }

        if (getenv('REDIS_CLUSTER_HOSTS_AND_PORTS')) {
            $this->markTestSkipped('Switching clients needs a single Redis node.');
        }

        $manager = app('redis');

        $manager->setDriver($client);
        $manager->purge();

        foreach (array_keys(config('database.redis', [])) as $name) {
            if (! in_array($name, ['client', 'options', 'clusters'], true)) {
                $manager->purge($name);
            }
        }

        Redis::clearResolvedInstances();
    }
}
