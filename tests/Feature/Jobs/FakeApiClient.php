<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

class FakeApiClient
{
    protected $baseUrl = 'https://api.example.com';

    private $apiSecretValue = 'abc';
}
