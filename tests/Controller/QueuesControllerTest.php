<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\UniqueJob;

class QueuesControllerTest extends ControllerTest
{
    public function test_a_queue_can_be_emptied()
    {
        Queue::push(new BasicJob);
        Queue::later(60, new BasicJob);
        UniqueJob::dispatch('pending');
        UniqueJob::dispatch('delayed')->delay(60);
        $other = Queue::push(new BasicJob, '', 'other');

        $this->actingAs(new Fakes\User)
            ->delete('/horizon/api/queues/redis/default')
            ->assertOk()
            ->assertExactJson(['deleted' => 4]);

        $this->assertSame(0, Redis::connection()->llen('queues:default'));
        $this->assertSame(0, Redis::connection()->zcard('queues:default:delayed'));
        $this->assertSame(1, Redis::connection()->llen('queues:other'));
        $this->assertSame([$other], resolve(JobRepository::class)->getPending()->pluck('id')->all());
        $this->assertTrue(Cache::lock(UniqueLock::getKey(new UniqueJob('pending')), 10)->get());
        $this->assertTrue(Cache::lock(UniqueLock::getKey(new UniqueJob('delayed')), 10)->get());
    }

    public function test_the_connection_must_be_a_configured_redis_connection()
    {
        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/queues/sync/default')->assertStatus(422);

        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/queues/missing/default')->assertStatus(422);
    }

    public function test_internal_queue_keys_can_not_be_emptied()
    {
        Queue::later(60, new BasicJob);

        $this->actingAs(new Fakes\User)->deleteJson('/horizon/api/queues/redis/default:delayed')->assertStatus(422);

        $this->assertSame(1, Redis::connection()->zcard('queues:default:delayed'));
    }
}
