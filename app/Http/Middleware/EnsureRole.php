<?php

namespace App\Http\Middleware;

use App\Support\Api;
use Closure;
use Illuminate\Http\Request;

class EnsureRole
{
    /** Usage: EnsureRole::class.':student' or EnsureRole::class.':registrar' */
    public function handle(Request $request, Closure $next, string $role)
    {
        $user = $request->user();
        if (!$user) {
            return Api::fail(401, 'Log in to continue.');
        }
        if ($user->role !== $role) {
            return Api::fail(403, 'You do not have access to this.');
        }
        return $next($request);
    }
}
