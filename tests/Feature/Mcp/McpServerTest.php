<?php

namespace Laravel\Horizon\Tests\Feature\Mcp;

use Laravel\Horizon\Mcp\HorizonServer;
use Laravel\Mcp\Facades\Mcp;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class McpServerTest extends McpTestCase
{
    public function test_the_local_server_is_registered()
    {
        $this->assertNotNull(Mcp::getLocalServer('horizon'));
    }

    #[DefineEnvironment('disableMcp')]
    public function test_nothing_is_registered_when_disabled()
    {
        $this->assertNull(Mcp::getLocalServer('horizon'));
    }

    public function test_every_tool_is_read_only()
    {
        $tools = collect(HorizonServer::tools()->items());

        $this->assertEqualsCanonicalizing([
            'queue-overview', 'list-supervisors', 'list-jobs', 'list-failure-groups', 'get-job',
            'get-metrics', 'get-trends', 'list-batches', 'get-batch', 'get-redis-insight',
        ], $tools->pluck('name')->all());

        $this->assertTrue($tools->every(fn ($tool) => ($tool['annotations']['readOnlyHint'] ?? false) === true));
    }

    /**
     * Disable the MCP server.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function disableMcp($app)
    {
        $app['config']->set('horizon.mcp.enabled', false);
    }
}
