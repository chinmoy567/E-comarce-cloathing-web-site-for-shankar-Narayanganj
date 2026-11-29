<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cache-Control for the read-only public catalogue (spec 07).
 *   cache.header:shared   cookie-free responses (JSON, sitemap, robots): shared caches may keep them briefly.
 *   cache.header:browser  HTML pages: the browser only. A page carries a CSRF token, a session cookie and
 *                         the signed-in header, so a shared cache must never store it.
 */
class CacheControlHeader
{
    public function handle(Request $request, Closure $next, string $scope = 'browser'): Response
    {
        $response = $next($request);

        if ($request->isMethod('GET') && $response->isSuccessful()) {
            $response->headers->set('Cache-Control', $scope === 'shared'
                ? 'public, max-age=60, stale-while-revalidate=300'
                : 'private, max-age=60');
        }

        return $response;
    }
}
