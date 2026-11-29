<?php

namespace App\Http\Middleware;

use App\Exceptions\PayloadTooLarge;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 11-security-hardening.md §11.4: ordinary requests are capped (100 KB by default).
 * Paths listed in frabrilike.request.large_body_paths (uploads, spec 06) get their
 * own separate cap. PHP's post_max_size remains the outer bound.
 */
class LimitRequestBody
{
    public function handle(Request $request, Closure $next): Response
    {
        $limitKb = $this->limitFor($request);

        if ($this->bodySize($request) > $limitKb * 1024) {
            throw new PayloadTooLarge();
        }

        return $next($request);
    }

    private function limitFor(Request $request): int
    {
        $patterns = (array) config('frabrilike.request.large_body_paths', []);
        if ($patterns !== [] && $request->is(...$patterns)) {
            return (int) config('frabrilike.request.large_body_max_kb');
        }

        return (int) config('frabrilike.request.max_body_kb', 100);
    }

    private function bodySize(Request $request): int
    {
        $declared = $request->server('CONTENT_LENGTH') ?? $request->header('Content-Length');
        if (is_numeric($declared)) {
            return (int) $declared;
        }

        // No (or chunked) Content-Length: measure what was actually sent.
        if (str_starts_with((string) $request->header('Content-Type'), 'multipart/form-data')) {
            return 0; // bounded by post_max_size and the upload validators
        }

        return strlen((string) $request->getContent());
    }
}
