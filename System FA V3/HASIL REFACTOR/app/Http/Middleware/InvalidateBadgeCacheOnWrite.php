<?php

namespace App\Http\Middleware;

use App\Http\Controllers\DiagnosticController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class InvalidateBadgeCacheOnWrite
{
    /**
     * Immediately invalidate sidebar badge counts cache after any successful API mutation.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true) &&
            $response->getStatusCode() >= 200 &&
            $response->getStatusCode() < 300
        ) {
            $path = $request->path();
            if (!in_array($path, ['api/login', 'api/logout', 'api/admin/cms-login', 'api/admin/cms-logout'], true)) {
                DiagnosticController::invalidateBadgeCache();
            }
        }

        return $response;
    }
}
