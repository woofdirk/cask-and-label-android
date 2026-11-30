<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Webweaver\Core\Libraries\Http\ApiError;

/**
 * A rate limit per client address, also for signed-in callers: `ipThrottle:<capacity>,<seconds>,<bucket>`. The core's
 * `throttle` counts per account once signed in; trying invite codes needs both (gap G-6: 30/hour per address, so
 * many accounts on one machine don't each get their own tries). `429 rate_limited` with `Retry-After`.
 */
class IpThrottleFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (ENVIRONMENT === 'testing' && ! config('WebweaverCore')->throttleInTests) {
            return null;
        }
        $capacity = (int) ($arguments[0] ?? 10);
        $seconds  = (int) ($arguments[1] ?? 60);
        $bucket   = $arguments[2] ?? ($request->getMethod() . ' ' . $request->getUri()->getPath());
        $key      = 'ipthrottle_' . md5($request->getIPAddress() . '|' . $bucket);

        $throttler = service('throttler');
        if ($throttler->check($key, $capacity, $seconds)) {
            return null;
        }

        return ApiError::respond(service('response'), 429, 'rate_limited')
            ->setHeader('Retry-After', (string) max(1, $throttler->getTokenTime()));
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
