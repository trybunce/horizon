<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

class SlowJob
{
    public function handle()
    {
        // Printing ends a PHP script whose output nobody reads any more, unless it was told to ignore that...
        for ($i = 0; $i < 4; $i++) {
            usleep(500 * 1000);

            echo '.';
        }
    }
}
