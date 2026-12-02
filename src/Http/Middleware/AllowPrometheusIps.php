<?php

namespace Laravel\Horizon\Http\Middleware;

use Laravel\Horizon\Exceptions\ForbiddenException;
use Symfony\Component\HttpFoundation\IpUtils;

class AllowPrometheusIps
{
    /**
     * Handle the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return \Illuminate\Http\Response|null
     */
    public function handle($request, $next)
    {
        if (! $this->allows($request->ip(), $this->allowedIps())) {
            throw ForbiddenException::make();
        }

        return $next($request);
    }

    /**
     * Determine if the given IP address is allowed by any of the given entries.
     *
     * An entry is an exact IPv4 or IPv6 address, a CIDR range of either, or "*" for any
     * address. Malformed entries never match.
     *
     * @param  string|null  $ip
     * @param  array<int, string>  $allowed
     * @return bool
     */
    public function allows($ip, array $allowed)
    {
        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (in_array('*', $allowed, true)) {
            return true;
        }

        return IpUtils::checkIp($ip, array_values(array_filter($allowed, 'is_string')));
    }

    /**
     * Get the allowed IP addresses and ranges from the configuration.
     *
     * The configuration may be a comma separated string or an array.
     *
     * @return array<int, string>
     */
    public function allowedIps()
    {
        $allowed = config('horizon.prometheus.allowed_ips', '127.0.0.1,::1');

        $entries = is_array($allowed) ? $allowed : explode(',', (string) $allowed);

        return collect($entries)
            ->map(fn ($entry) => trim((string) $entry))
            ->filter(fn ($entry) => $entry !== '')
            ->values()
            ->all();
    }
}
