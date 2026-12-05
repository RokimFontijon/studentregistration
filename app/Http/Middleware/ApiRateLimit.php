<?php

namespace App\Http\Middleware;

use App\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class ApiRateLimit
{
    /** Usage: ApiRateLimit::class.':auth,10,60'  (name, max attempts, window in seconds) */
    public function handle(Request $request, Closure $next, string $name = 'api', int $max = 10, int $seconds = 60)
    {
        $key = $name . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return Api::fail(429, 'Too many attempts. Wait a minute and try again.');
        }
        RateLimiter::hit($key, $seconds);
        return $next($request);
    }
}
