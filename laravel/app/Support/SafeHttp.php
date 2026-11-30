<?php

namespace App\Support;

use App\Exceptions\Upstream;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * The one way to call an outside provider (spec 04, security skill §6 SSRF; used by the
 * courier, risk-check and Meta integrations). It only allows https URLs on hosts taken
 * from the providers' configured base URLs, never a private, loopback or link-local
 * address, never follows redirects, and always sets timeouts well below PHP's
 * max_execution_time so a slow provider cannot hold a worker (§11.4).
 *
 * Credentials are attached by the caller; this wrapper never logs them.
 */
final class SafeHttp
{
    public const CONNECT_TIMEOUT = 5;

    public const TIMEOUT = 10;

    public const MAX_RESPONSE_BYTES = 2_097_152;

    /**
     * @throws Upstream when the URL is not allowed
     */
    public static function client(string $url): PendingRequest
    {
        self::assertAllowed($url);

        return Http::connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT)
            ->withoutRedirecting()
            ->withOptions(['on_headers' => function (\Psr\Http\Message\ResponseInterface $response): void {
                // Refuse a body the provider says is too big before downloading it.
                if ((int) $response->getHeaderLine('Content-Length') > self::MAX_RESPONSE_BYTES) {
                    throw new \RuntimeException('Response too large.');
                }
            }])
            ->acceptJson();
    }

    /** @throws Upstream */
    public static function assertAllowed(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw self::refuse();
        }

        if (! in_array($host, self::allowedHosts(), true)) {
            throw self::refuse();
        }

        // A literal IP is checked directly; a name is resolved and every address must be public.
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if ($addresses === []) {
            throw self::refuse();
        }

        foreach ($addresses as $ip) {
            if (! self::isPublic($ip)) {
                throw self::refuse();
            }
        }
    }

    /** @return list<string> */
    public static function allowedHosts(): array
    {
        // The extra allowlist plus the host of each configured provider base URL (spec 14).
        $providers = array_map(
            fn (string $key) => parse_url((string) config("services.{$key}.base_url", ''), PHP_URL_HOST),
            ['pathao', 'steadfast', 'bd_courier', 'meta'],
        );

        return array_values(array_unique(array_filter(array_map(
            fn ($h) => strtolower(trim((string) $h)),
            [...(array) config('services.outbound_hosts', []), ...$providers],
        ))));
    }

    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        // Tests and local checks can pin an answer with config('services.outbound_resolve').
        $pinned = ((array) config('services.outbound_resolve', []))[$host] ?? null;
        if (is_array($pinned)) {
            return array_values($pinned);
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records)));
    }

    private static function refuse(): Upstream
    {
        return new Upstream('The request to the external service was refused.');
    }
}
