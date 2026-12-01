<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * 11-security-hardening.md §11.5. One explicit CSP for the whole app; spec 04 owns
 * the policy and any new origin is added here only. Meta Pixel origins (spec 18)
 * are the only third party. Inline scripts must carry the per-request nonce:
 * use {{ Vite::cspNonce() }} or @vite (which adds it automatically).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->remove('X-Powered-By');
        // Limit counters would tell an attacker exactly how much budget is left (spec 04, §11.2).
        $headers->remove('X-RateLimit-Limit');
        $headers->remove('X-RateLimit-Remaining');

        // Local debug error pages use inline styles/scripts; production never shows them.
        if (! (config('app.debug') && $response->getStatusCode() >= 500)) {
            $headers->set('Content-Security-Policy', $this->policy($nonce));
        }

        if (app()->isProduction() && $request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    private function policy(string $nonce): string
    {
        $script = ["'self'", "'nonce-{$nonce}'", 'https://connect.facebook.net'];
        $style = ["'self'", "'nonce-{$nonce}'"];
        $connect = ["'self'", 'https://connect.facebook.net', 'https://www.facebook.com'];

        // Local `npm run dev`: allow the Vite dev server and its HMR socket.
        if ($dev = $this->viteDevOrigin()) {
            $script[] = $dev;
            $style = ["'self'", "'unsafe-inline'", $dev]; // Vite injects <style> tags without a nonce
            $connect[] = $dev;
            $connect[] = preg_replace('#^http#', 'ws', $dev);
        }

        return implode('; ', [
            "default-src 'self'",
            'script-src '.implode(' ', $script),
            'style-src '.implode(' ', $style),
            // The Pixel sends events as an image to www.facebook.com/tr. Its own error beacon (connect.facebook.net) is
            // deliberately NOT allowed: diagnostics only, and it would widen img-src for no business value (Step 24).
            "img-src 'self' data: https://www.facebook.com",
            "font-src 'self'",
            'connect-src '.implode(' ', $connect),
            "frame-ancestors 'none'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ]);
    }

    private function viteDevOrigin(): ?string
    {
        if (app()->isProduction() || ! Vite::isRunningHot()) {
            return null;
        }

        $url = trim((string) @file_get_contents(public_path('hot')));
        $parts = parse_url($url);

        return isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')
            : null;
    }
}
