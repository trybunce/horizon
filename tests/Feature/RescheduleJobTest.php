<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Tests\IntegrationTest;

class RescheduleJobTest extends IntegrationTest
{
    public function test_a_delayed_job_can_be_rescheduled_on_its_queue()
    {
        Queue::later(60, new Jobs\BasicJob);
        Queue::later(120, new Jobs\BasicJob);

        [$payload] = array_keys($this->delayed());

        $this->assertTrue(Queue::connection('redis')->reschedule('default', $payload, 2000000000));
        $this->assertEquals(2000000000, $this->delayed()[$payload]);
        $this->assertSame($payload, array_key_last($this->delayed()));
    }

    public function test_a_job_that_is_no_longer_delayed_is_not_rescheduled_on_its_queue()
    {
        Queue::push(new Jobs\BasicJob);

        $payload = Redis::connection()->lindex('queues:default', 0);

        $this->assertFalse(Queue::connection('redis')->reschedule('default', $payload, 2000000000));
        $this->assertSame([], $this->delayed());
        $this->assertSame([$payload], Redis::connection()->lrange('queues:default', 0, -1));
    }

    /**
     * Get the raw payloads delayed on the default queue, with the time they become available.
     *
     * @return array
     */
    protected function delayed()
    {
        return Redis::connection()->zrange('queues:default:delayed', 0, -1, ['withscores' => true]);
    }
}
