<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;

class EncryptedUniqueUntilProcessingJob extends UniqueUntilProcessingJob implements ShouldBeEncrypted
{
    //
}
