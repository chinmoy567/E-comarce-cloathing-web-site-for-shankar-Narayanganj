<?php

namespace App\Services\Fraud\Providers;

use App\Enums\RiskLevel;
use App\Exceptions\Upstream;
use App\Support\SafeHttp;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BD Courier adapter (09-fraud-risk-check §7.3), written against the provider's published developer docs
 * (https://bdcourier.com/api-docs#endpoints) and checked live on 2026-11-06:
 *
 *   POST {BD_COURIER_BASE_URL}/courier-check     Authorization: Bearer <API key>     body {"phone": "01XXXXXXXXX"}
 *   -> { status: "success", data: { <courier>: {...}, summary: { total_parcel, success_parcel, cancelled_parcel, success_ratio } },
 *        risk_verdict: { level: "safe"|"low"|"medium"|"high"|"danger" (live also "high_risk"), ... } }
 *
 * There is no numeric score, so riskScore is always null. `cancelled_parcel` is the closest field to "returned" (§7.5).
 * success_ratio is not stored: it is derived from the counts for display. Only the normalized phone is sent (§7.9).
 */
final class BdCourierProvider implements RiskCheckProvider
{
    public const KEY = 'BD_COURIER';

    /** Provider band to our level. Only known bands are mapped; anything else is UNKNOWN and logged. */
    private const BANDS = [
        'safe' => RiskLevel::LOW, 'low' => RiskLevel::LOW, 'low_risk' => RiskLevel::LOW,
        'medium' => RiskLevel::MEDIUM, 'medium_risk' => RiskLevel::MEDIUM,
        'high' => RiskLevel::HIGH, 'high_risk' => RiskLevel::HIGH, 'danger' => RiskLevel::HIGH,
    ];

    public function key(): string
    {
        return self::KEY;
    }

    public function isConfigured(): bool
    {
        return trim((string) config('services.bd_courier.api_key')) !== '';
    }

    public function check(string $normalizedPhone): RiskCheckResult
    {
        $key = trim((string) config('services.bd_courier.api_key'));
        if ($key === '') {
            throw new RiskProviderException('Risk provider is not configured.');
        }

        $url = rtrim((string) config('services.bd_courier.base_url'), '/').'/courier-check';

        try {
            $response = SafeHttp::client($url)
                ->timeout((int) config('frabrilike.risk_check.timeout_seconds', 8))
                ->withToken($key)
                ->asJson()
                ->post($url, ['phone' => $normalizedPhone]);
        } catch (Upstream) {
            throw new RiskProviderException('Risk provider could not be reached.', ['reason' => 'refused']);
        } catch (Throwable) {
            throw new RiskProviderException('Risk provider could not be reached.', ['reason' => 'unreachable']);
        }

        if (! $response->successful()) {
            throw new RiskProviderException('Risk provider returned an error status.', ['httpStatus' => $response->status()]);
        }

        try {
            $body = $response->json();
        } catch (Throwable) {
            $body = null;
        }
        if (! is_array($body)) {
            throw new RiskProviderException('Risk provider returned a non-JSON response.');
        }

        return self::map($body);
    }

    /**
     * Pure mapping of a parsed body to a result.
     *
     * @param  array<mixed>  $body
     *
     * @throws RiskProviderException
     */
    public static function map(array $body): RiskCheckResult
    {
        $data = $body['data'] ?? null;
        $summary = is_array($data) ? ($data['summary'] ?? null) : null;
        if (($body['status'] ?? null) !== 'success' || ! is_array($data) || ! is_array($summary) || ($summary !== [] && array_is_list($summary))) {
            throw new RiskProviderException('Unrecognised risk provider response shape.');
        }

        $total = self::count($summary['total_parcel'] ?? null);

        // No courier history: absence of history is not risk (§7.8).
        if ($total === 0) {
            return new RiskCheckResult(RiskLevel::UNKNOWN, null, null, null, null, $body);
        }

        $verdict = $body['risk_verdict'] ?? null;
        $band = is_array($verdict) ? ($verdict['level'] ?? null) : null;
        $level = is_string($band) ? (self::BANDS[strtolower($band)] ?? null) : null;
        if ($level === null) {
            Log::warning('Risk provider returned an unrecognised or missing risk band; mapped to UNKNOWN', ['band' => is_string($band) ? $band : null]);
            $level = RiskLevel::UNKNOWN;
        }

        return new RiskCheckResult(
            $level,
            null,
            $total,
            self::count($summary['success_parcel'] ?? null),
            self::count($summary['cancelled_parcel'] ?? null),
            $body,
        );
    }

    /** A non-negative integer count, or null when absent or not a clean count (never 0 as a placeholder, §7.5). */
    private static function count(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }
}
