<?php

namespace App\Services\Courier\Adapters;

use App\Exceptions\Upstream;
use App\Services\Courier\CourierCallException;
use App\Support\SafeHttp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * The one way an adapter talks to its provider: SafeHttp (https only, allowlisted host, no private targets, no
 * redirects, bounded response) with an explicit per-call timeout. Failures become a sanitized CourierCallException,
 * so no credential, URL or raw body ever reaches an error message.
 */
trait SendsProviderRequests
{
    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, json: mixed}
     *
     * @throws CourierCallException
     */
    protected function send(string $label, string $method, string $url, array $headers = [], ?array $body = null): array
    {
        try {
            $request = SafeHttp::client($url)
                ->timeout((int) config('frabrilike.courier.call_timeout_seconds', 12))
                ->withHeaders($headers);

            /** @var Response $response */
            $response = $body === null
                ? $request->send($method, $url)
                : $request->asJson()->send($method, $url, ['json' => $body]);
        } catch (Upstream) {
            // Refused before anything was sent, so no parcel can exist.
            throw new CourierCallException("{$label} could not be reached.", null, CourierCallException::NOT_CREATED);
        } catch (ConnectionException) {
            throw new CourierCallException("{$label} could not be reached.");
        } catch (Throwable) {
            // Includes an oversized response: the provider may have acted, so the outcome is unknown.
            throw new CourierCallException("{$label} could not be reached.");
        }

        $json = null;
        try {
            $json = $response->json();
        } catch (Throwable) {
            // A non-JSON body falls through as null.
        }

        return ['status' => $response->status(), 'json' => $json];
    }

    /** "YYYY-MM-DD HH:MM:SS" in Bangladesh time (or ISO 8601) to ISO 8601 UTC, or null when unparsable. */
    protected function toIso(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            $time = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)
                ? new \DateTimeImmutable($value, new \DateTimeZone('Asia/Dhaka'))
                : new \DateTimeImmutable($value);

            return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        } catch (Throwable) {
            return null;
        }
    }

    /** Provider vocabulary that is not PII or a secret, sanitized and bounded anyway before it is shown. */
    protected function shown(string $key): string
    {
        $clean = substr((string) preg_replace('/[^a-z0-9_]/', '', $key), 0, 40);

        return $clean === '' ? 'empty' : $clean;
    }
}
