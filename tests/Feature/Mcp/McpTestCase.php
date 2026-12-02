<?php

namespace Laravel\Horizon\Tests\Feature\Mcp;

use Laravel\Horizon\Tests\IntegrationTest;
use Laravel\Mcp\Server\McpServiceProvider;
use Laravel\Mcp\Server\Testing\TestListResponse;
use Laravel\Mcp\Server\Testing\TestResponse;

abstract class McpTestCase extends IntegrationTest
{
    protected function setUp(): void
    {
        if (! class_exists(McpServiceProvider::class)) {
            $this->markTestSkipped('The MCP server requires the laravel/mcp package.');
        }

        parent::setUp();

        TestResponse::macro('data', function () {
            return json_decode($this->response->toArray()['result']['content'][0]['text'] ?? 'null', true);
        });

        TestResponse::macro('text', function () {
            return $this->response->toJson();
        });

        TestListResponse::macro('items', function () {
            return $this->items;
        });
    }

    /**
     * Get the service providers for the package.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return array
     */
    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), McpServiceProvider::class];
    }
}
