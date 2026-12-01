<?php

namespace Laravel\Horizon\Tests\Feature\Mcp;

use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Horizon;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class McpWebServerTest extends McpTestCase
{
    public function test_the_route_is_not_registered_by_default()
    {
        $this->assertFalse(Route::has('horizon.mcp'));
    }

    #[DefineEnvironment('enableWebServer')]
    public function test_requests_are_forbidden_without_the_view_horizon_gate()
    {
        Horizon::auth(fn () => false);

        $this->initialize('/horizon/mcp')->assertForbidden();
    }

    #[DefineEnvironment('enableWebServer')]
    public function test_requests_are_served_with_the_view_horizon_gate()
    {
        Horizon::auth(fn () => true);

        $this->initialize('/horizon/mcp')
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', 'Horizon');
    }

    #[DefineEnvironment('enableWebServerOnCustomPathWithMiddleware')]
    public function test_the_middleware_runs_before_the_gate_on_a_custom_path()
    {
        Horizon::auth(fn () => false);

        $this->initialize('/agents/horizon')->assertUnauthorized();
    }

    /**
     * Send an MCP initialize request to the given path.
     *
     * @param  string  $path
     * @return \Illuminate\Testing\TestResponse
     */
    protected function initialize($path)
    {
        return $this->postJson($path, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'test', 'version' => '1.0.0'],
            ],
        ]);
    }

    /**
     * Enable the MCP web server.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function enableWebServer($app)
    {
        $app['config']->set('horizon.mcp.web.enabled', true);
    }

    /**
     * Enable the MCP web server on a custom path behind the authentication middleware.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function enableWebServerOnCustomPathWithMiddleware($app)
    {
        $app['config']->set('horizon.mcp.web', [
            'enabled' => true,
            'path' => 'agents/horizon',
            'middleware' => ['auth'],
        ]);
    }
}
