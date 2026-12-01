<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class MailableWithArguments extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public $invoice,
        protected $apiToken,
    ) {
    }
}
