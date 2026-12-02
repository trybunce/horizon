<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;

class EncryptedUniqueJob extends UniqueJob implements ShouldBeEncrypted
{
    //
}
