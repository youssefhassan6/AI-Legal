<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts a route to admin users. Assumes the `auth` middleware ran first,
 * so an unauthenticated visitor is already redirected/401'd before reaching here.
 */
class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->is_admin) {
            abort(403, 'Admin access required.');
        }

        return $next($request);
    }
}
