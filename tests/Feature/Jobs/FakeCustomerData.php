<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

class FakeCustomerData
{
    public $name = 'Ada';

    public $sessionId = 's-1';

    public $client;

    protected $internalNote = 'internal';

    private $privateValue = 'private';

    public function __construct()
    {
        $this->client = new FakeApiClient;
    }
}
