<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * يسجّل كل زيارة (IP والمسار ووكيل المستخدم) في قناة منفصلة لمتابعة
 * من يزور رابط العرض التوضيحي العام وهل ما زال نشطاً.
 */
class LogVisits
{
    private const IGNORED_PREFIXES = ['build/', 'images/', 'fonts/'];
    private const IGNORED_PATHS = ['favicon.ico', 'up'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($this->shouldLog($request)) {
            Log::channel('visits')->info(sprintf(
                '%s  %-4s %-40s %d  %s',
                $request->ip(),
                $request->method(),
                '/' . $request->path(),
                $response->getStatusCode(),
                $request->userAgent() ?: '-',
            ));
        }

        return $response;
    }

    private function shouldLog(Request $request): bool
    {
        $path = $request->path();

        if (Str::startsWith($path, self::IGNORED_PREFIXES)) {
            return false;
        }

        return ! in_array($path, self::IGNORED_PATHS, true);
    }
}
