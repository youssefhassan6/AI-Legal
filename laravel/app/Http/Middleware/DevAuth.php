<?php

namespace App\Http\Middleware;

use App\Services\DevAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DevAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        // The developer panel is a separate role from the app admin. A user
        // authenticated into the admin dashboard must never reach it, even if
        // a stale dev_auth flag is still present in the session.
        if ($request->user()) {
            DevAudit::record(DevAudit::DENIED_ADMIN, $request);

            abort(403, 'The developer panel is a separate role from the admin dashboard.');
        }

        if (! $request->session()->get('dev_auth')) {
            return $this->refuse($request);
        }

        // A bare boolean in the session used to be the whole of this check, so a
        // single stolen cookie was full panel access for as long as the session
        // lived. The two checks below bound that: to one address and client, and
        // to one idle window.
        if (! $this->bindingMatches($request)) {
            DevAudit::record(DevAudit::DENIED_BINDING, $request);

            return $this->refuse($request, forget: true);
        }

        if ($this->isIdle($request)) {
            DevAudit::record(DevAudit::DENIED_IDLE, $request);

            return $this->refuse($request, forget: true);
        }

        $request->session()->put('dev_auth_seen', now()->timestamp);

        return $next($request);
    }

    /**
     * Bind the session to where it was established.
     *
     * The user agent is hashed rather than stored: it is fingerprintable data and
     * the session payload is not the place to keep more of it than is needed.
     */
    private function bindingMatches(Request $request): bool
    {
        $session = $request->session();

        $expectedIp = $session->get('dev_auth_ip');
        $expectedUa = $session->get('dev_auth_ua');

        // A session created before this check existed carries neither value.
        // Treat it as unverifiable and require signing in once more, rather than
        // grandfathering a session that cannot be checked.
        if ($expectedIp === null || $expectedUa === null) {
            return false;
        }

        return hash_equals((string) $expectedIp, (string) $request->ip())
            && hash_equals((string) $expectedUa, self::fingerprint($request));
    }

    private function isIdle(Request $request): bool
    {
        $lastSeen = $request->session()->get('dev_auth_seen');

        if ($lastSeen === null) {
            return true;
        }

        $limit = (int) config('services.dev.idle_minutes', 30);

        return (now()->timestamp - (int) $lastSeen) > $limit * 60;
    }

    public static function fingerprint(Request $request): string
    {
        return hash('sha256', (string) $request->userAgent());
    }

    private function refuse(Request $request, bool $forget = false): Response
    {
        if ($forget) {
            $request->session()->forget([
                'dev_auth', 'dev_auth_ip', 'dev_auth_ua', 'dev_auth_seen',
            ]);
        }

        if ($request->is('dev/api/*')) {
            abort(401, 'Unauthenticated.');
        }

        return redirect()->route('dev.login');
    }
}
