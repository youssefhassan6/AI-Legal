<?php

namespace App\Http\Middleware;

use App\Services\DevAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Address allowlist for the developer panel, evaluated before anything else.
 *
 * Refuses with 404 rather than 403: a 403 tells an unexpected caller that there
 * is a panel here worth coming back for. An empty allowlist means no address
 * restriction — the panel is still gated by DEV_PANEL_ENABLED and its own
 * credentials.
 */
class DevPanelAllowlist
{
    public function handle(Request $request, Closure $next): Response
    {
        $allowlist = config('services.dev.allowlist', []);

        if ($allowlist === []) {
            return $next($request);
        }

        if (! in_array($request->ip(), $allowlist, true)) {
            DevAudit::record(DevAudit::DENIED_ALLOWLIST, $request);

            abort(404);
        }

        return $next($request);
    }
}
