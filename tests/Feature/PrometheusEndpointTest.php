<?php

namespace Laravel\Horizon\Tests\Feature;

use Closure;
use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Http\Middleware\AllowPrometheusIps;
use Laravel\Horizon\Tests\IntegrationTest;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;

class PrometheusEndpointTest extends IntegrationTest
{
    public function test_route_is_not_registered_when_disabled()
    {
        $this->assertFalse(Route::has('horizon.prometheus'));

        $this->assertSame('horizon.index', Route::getRoutes()->match(
            request()->create('/horizon/prometheus')
        )->getName());
    }

    #[DefineEnvironment('enablePrometheus')]
    public function test_scrape_is_served_without_session_or_dashboard_authorization()
    {
        $response = $this->get('/horizon/prometheus');

        $response->assertOk();
        $this->assertStringStartsWith('text/plain; version=0.0.4', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('horizon_info{name=', $response->getContent());
        $this->assertEmpty($response->headers->getCookies());
    }

    #[DefineEnvironment('enablePrometheus')]
    public function test_scrape_is_forbidden_to_ips_that_are_not_allowed()
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->get('/horizon/prometheus')
            ->assertForbidden();
    }

    #[DefineEnvironment('enablePrometheusOnCustomPathWithMiddleware')]
    public function test_custom_path_and_middleware_run_after_the_allowlist()
    {
        $this->get('/metrics/horizon')->assertStatus(401);

        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->get('/metrics/horizon')
            ->assertForbidden();
    }

    #[DataProvider('allowlistProvider')]
    public function test_allowlist_matching($ip, array $allowed, $expected)
    {
        $this->assertSame($expected, (new AllowPrometheusIps)->allows($ip, $allowed));
    }

    public static function allowlistProvider()
    {
        return [
            'exact IPv4' => ['127.0.0.1', ['127.0.0.1'], true],
            'other IPv4' => ['127.0.0.2', ['127.0.0.1'], false],
            'IPv4 CIDR' => ['10.20.30.40', ['10.20.0.0/16'], true],
            'outside IPv4 CIDR' => ['10.21.30.40', ['10.20.0.0/16'], false],
            'exact IPv6' => ['::1', ['::1'], true],
            'expanded IPv6' => ['0:0:0:0:0:0:0:1', ['::1'], true],
            'other IPv6' => ['::2', ['::1'], false],
            'IPv6 CIDR' => ['2001:db8::42', ['2001:db8::/32'], true],
            'outside IPv6 CIDR' => ['2001:db9::42', ['2001:db8::/32'], false],
            'IPv4 against IPv6 only' => ['127.0.0.1', ['::1'], false],
            'wildcard' => ['203.0.113.9', ['*'], true],
            'wildcard IPv6' => ['2001:db8::1', ['*'], true],
            'wildcard is not a pattern' => ['203.0.113.9', ['203.0.113.*'], false],
            'malformed entries are ignored' => ['10.0.0.1', ['nope', '10.0.0.0/33', '::1/129', '300.1.1.1', '', '10.0.0.1'], true],
            'only malformed entries' => ['10.0.0.1', ['nope', '10.0.0.0/33', '10.0.0.1/abc'], false],
            'empty allowlist' => ['127.0.0.1', [], false],
            'missing request IP' => [null, ['*'], false],
            'malformed request IP' => ['localhost', ['*'], false],
        ];
    }

    public function test_allowed_ips_are_read_from_a_comma_separated_string_or_an_array()
    {
        config(['horizon.prometheus.allowed_ips' => ' 10.0.0.1 , ,::1,, 192.168.0.0/24 ']);

        $this->assertSame(['10.0.0.1', '::1', '192.168.0.0/24'], (new AllowPrometheusIps)->allowedIps());

        config(['horizon.prometheus.allowed_ips' => [' 10.0.0.1', '', '::1']]);

        $this->assertSame(['10.0.0.1', '::1'], (new AllowPrometheusIps)->allowedIps());

        config(['horizon.prometheus.allowed_ips' => null]);

        $this->assertSame([], (new AllowPrometheusIps)->allowedIps());
    }

    /**
     * Enable the Prometheus endpoint.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function enablePrometheus($app)
    {
        $app['config']->set('horizon.prometheus.enabled', true);
    }

    /**
     * Enable the Prometheus endpoint on a custom path behind a middleware that rejects every request.
     *
     * @param  \Illuminate\Foundation\Application  $app
     * @return void
     */
    protected function enablePrometheusOnCustomPathWithMiddleware($app)
    {
        $app['config']->set('horizon.prometheus.enabled', true);
        $app['config']->set('horizon.prometheus.path', 'metrics/horizon');
        $app['config']->set('horizon.prometheus.middleware', [RejectsScrapes::class]);
    }
}

class RejectsScrapes
{
    /**
     * Reject the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        abort(401);
    }
}
