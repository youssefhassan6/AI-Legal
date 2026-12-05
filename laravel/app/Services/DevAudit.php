<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Append-only trail of everything that happens in the developer panel.
 *
 * Written to its own log channel rather than a database table on purpose: the
 * panel exists to recover an environment whose configuration is broken, and in
 * that situation the database may well be exactly what is broken. A trail that
 * disappears when you most need it is not a trail.
 *
 * No secret value is ever recorded. An env change logs the KEY NAME only — the
 * same rule the panel already follows when displaying values.
 */
class DevAudit
{
    public const LOGIN_SUCCESS = 'login.success';

    public const LOGIN_FAILURE = 'login.failure';

    public const LOGOUT = 'logout';

    public const DENIED_ALLOWLIST = 'denied.allowlist';

    public const DENIED_IDLE = 'denied.idle';

    public const DENIED_BINDING = 'denied.binding';

    public const DENIED_ADMIN = 'denied.admin_session';

    public const ENV_UPDATE = 'env.update';

    public const DEPLOY_QUEUED = 'deploy.queued';

    public const AGENT_RESTART = 'agent.restart';

    public const CACHE_CLEAR = 'cache.clear';

    /**
     * @param  string|null  $detail  Never a secret value. For env changes, the key name.
     */
    public static function record(string $event, Request $request, ?string $detail = null): void
    {
        Log::channel('dev-audit')->info($event, array_filter([
            'ip' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 200),
            'path' => $request->path(),
            'detail' => $detail,
        ], fn ($value) => $value !== null && $value !== ''));
    }
}
