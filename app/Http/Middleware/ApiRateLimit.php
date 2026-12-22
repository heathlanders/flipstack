<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Applies the named 'api' rate limiter ahead of authentication.
 *
 * Laravel's middleware priority list sorts ThrottleRequests AFTER auth middleware, which would let
 * requests with invalid bearer tokens 401 without ever touching the limiter. This wrapper is not a
 * ThrottleRequests subclass, so it keeps its prepended position at the head of the api group and
 * every request (valid token, garbage token, none) is counted. See the 'api' limiter in
 * AppServiceProvider for the keying.
 */
class ApiRateLimit
{
    public function __construct(private ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next)
    {
        return $this->throttle->handle($request, $next, 'api');
    }
}
