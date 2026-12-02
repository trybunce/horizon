<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;

class EncryptedJobWithArguments implements ShouldBeEncrypted
{
    public function __construct(
        public $invoice,
    ) {
    }

    public function handle()
    {
        //
    }
}
