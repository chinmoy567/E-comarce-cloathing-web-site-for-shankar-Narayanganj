<?php

namespace App\Services\Courier\Adapters;

use App\Enums\ShipmentStatus;
use App\Services\Courier\Contracts\CourierAdapter;
use App\Services\Courier\CourierCallException;
use App\Services\Courier\Data\CancelResult;
use App\Services\Courier\Data\CourierShipmentRequest;
use App\Services\Courier\Data\CourierShipmentResult;
use App\Services\Courier\Data\NormalizedTracking;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Pathao Courier Merchant API adapter (spec 14, 04-courier §4.9).
 *
 * Endpoints and field shapes were confirmed against Pathao's sandbox and production in the legacy build:
 * POST /aladdin/api/v1/issue-token (password and refresh_token grants), POST /aladdin/api/v1/orders and
 * GET /aladdin/api/v1/orders/{consignment_id}/info. The bulk endpoint is deliberately unused: it is asynchronous and
 * returns no consignment_id, which the CREATING lock needs immediately.
 *
 * Deliberate limits, each confirmed or documented rather than assumed:
 *  - No cancel: the merchant API has no working cancel endpoint, so cancelShipment reports "not cancelled".
 *  - No lookup by merchant reference: findShipmentByReference returns null, so a retry after a failed creation can
 *    duplicate a parcel and the Order Panel warns about it (§4.11).
 *  - No webhook: status comes from polling (spec 15).
 *  - Location: city, zone and area ids are omitted; Pathao resolves the area from the address text.
 *
 * The access token is cached in the database cache and issued single-flight under Cache::lock, so concurrent requests
 * share one token request. Credentials come from .env only and never appear in a message, log line or error.
 */
final class PathaoAdapter implements CourierAdapter
{
    use SendsProviderRequests;

    public const KEY = 'pathao';

    private const API = '/aladdin/api/v1';

    private const TOKEN_CACHE_KEY = 'courier:pathao:token';

    private const TOKEN_LOCK = 'pathao-token';

    private const TOKEN_SAFETY_SECONDS = 60;

    private const DELIVERY_TYPE_NORMAL = 48;

    private const ITEM_TYPE_PARCEL = 2;

    private const MIN_WEIGHT_KG = 0.5;

    private const MAX_WEIGHT_KG = 10.0;

    private const ADDRESS_MIN = 10;

    private const ADDRESS_MAX = 220;

    private const NAME_MIN = 3;

    private const NAME_MAX = 100;

    /**
     * Pathao order_status_slug to the shared shipment vocabulary. Slugs are compared with `-` and spaces folded to `_`.
     * An unlisted slug is an error, never a guess (§4.9): the sync logs it and leaves the shipment unchanged.
     *
     * @var array<string, ShipmentStatus>
     */
    public const STATUS_MAP = [
        'pending' => ShipmentStatus::CREATED,
        'pickup_requested' => ShipmentStatus::CREATED,
        'assigned_for_pickup' => ShipmentStatus::CREATED,
        'picked' => ShipmentStatus::IN_TRANSIT,
        'picked_up' => ShipmentStatus::IN_TRANSIT,
        'at_the_sorting_hub' => ShipmentStatus::IN_TRANSIT,
        'in_transit' => ShipmentStatus::IN_TRANSIT,
        'received_at_last_mile_hub' => ShipmentStatus::IN_TRANSIT,
        'assigned_for_delivery' => ShipmentStatus::OUT_FOR_DELIVERY,
        'out_for_delivery' => ShipmentStatus::OUT_FOR_DELIVERY,
        'delivered' => ShipmentStatus::DELIVERED,
        'delivery_failed' => ShipmentStatus::DELIVERY_FAILED,
        'on_hold' => ShipmentStatus::DELIVERY_FAILED,
        'return' => ShipmentStatus::RETURNED,
        'returned' => ShipmentStatus::RETURNED,
        'return_in_transit' => ShipmentStatus::RETURNED,
        'return_id_created' => ShipmentStatus::RETURNED,
        'returned_to_merchant' => ShipmentStatus::RETURNED,
        'paid_return' => ShipmentStatus::RETURNED,
    ];

    public function key(): string
    {
        return self::KEY;
    }

    public function configSchema(): array
    {
        return [];
    }

    public function isConfigured(): bool
    {
        return $this->credentials() !== null;
    }

    public function createShipment(CourierShipmentRequest $request, array $config = []): CourierShipmentResult
    {
        $c = $this->requireCredentials();
        ['status' => $status, 'json' => $json] = $this->authed($c, 'POST', '/orders', $this->orderBody($request, $c['store_id']));

        $id = data_get($json, 'data.consignment_id');
        if ($status !== 200 || ! is_string($id) || $id === '') {
            // A 200 without a consignment id is a malformed success: the parcel may exist (UNKNOWN by default).
            throw new CourierCallException($this->describeFailure($status, $json), $status);
        }

        return new CourierShipmentResult($id, null, $id);
    }

    public function findShipmentByReference(string $orderReference, array $config = []): ?CourierShipmentResult
    {
        return null; // Pathao has no lookup by merchant reference.
    }

    public function getShipmentDetails(string $courierOrderId, array $config = []): NormalizedTracking
    {
        return $this->fetchTracking($courierOrderId);
    }

    public function trackShipment(string $courierOrderId, array $config = []): NormalizedTracking
    {
        return $this->fetchTracking($courierOrderId);
    }

    public function cancelShipment(string $courierOrderId, array $config = []): CancelResult
    {
        return new CancelResult(false, 'Pathao does not support cancelling a parcel through the merchant API. Cancel it from the Pathao merchant panel.');
    }

    /** Maps a Pathao slug to the shared vocabulary, or throws an unrecognized-status error. */
    public static function mapStatus(mixed $slug): ShipmentStatus
    {
        $key = is_string($slug) ? strtolower(preg_replace('/[-\s]+/', '_', trim($slug)) ?? '') : '';
        $status = self::STATUS_MAP[$key] ?? null;
        if ($status === null) {
            $shown = substr((string) preg_replace('/[^a-z0-9_]/', '', $key), 0, 40) ?: 'empty';
            throw new CourierCallException("Pathao returned a status this platform does not recognise ({$shown}).", null, null, true);
        }

        return $status;
    }

    /** @return array<string, mixed> the Pathao order body (a recipient phone or name that Pathao would refuse is refused here) */
    public function orderBody(CourierShipmentRequest $request, int $storeId): array
    {
        $name = trim((string) $request->recipient['name']);
        if (mb_strlen($name) < self::NAME_MIN) {
            throw new CourierCallException('The recipient name is too short for Pathao (minimum 3 characters).', null, CourierCallException::NOT_CREATED);
        }

        $weightKg = min(self::MAX_WEIGHT_KG, max(self::MIN_WEIGHT_KG, $request->weightGrams / 1000));
        $quantity = array_sum(array_column($request->items, 'quantity'));
        $description = mb_substr(implode(', ', array_map(fn ($i) => "{$i['name']} x{$i['quantity']}", $request->items)), 0, 250);

        return array_filter([
            'store_id' => $storeId,
            'merchant_order_id' => $request->orderReference,
            'recipient_name' => mb_substr($name, 0, self::NAME_MAX),
            'recipient_phone' => CourierPhone::normalize((string) $request->recipient['phone']),
            'recipient_address' => $this->address($request->recipient),
            'delivery_type' => self::DELIVERY_TYPE_NORMAL,
            'item_type' => self::ITEM_TYPE_PARCEL,
            'item_quantity' => max(1, $quantity),
            'item_weight' => $weightKg,
            'item_description' => $description,
            'special_instruction' => $request->deliveryInstructions ? mb_substr($request->deliveryInstructions, 0, 250) : null,
            // Whole taka; 0 for a prepaid bKash order so the customer is never charged twice (§4.4).
            'amount_to_collect' => max(0, (int) round((float) $request->codAmount)),
        ], fn ($v) => $v !== null && $v !== '');
    }

    // ---- internals ---------------------------------------------------------------------------------------------

    /** @return array{base_url: string, client_id: string, client_secret: string, username: string, password: string, store_id: int}|null */
    private function credentials(): ?array
    {
        $s = (array) config('services.pathao', []);
        foreach (['client_id', 'client_secret', 'username', 'password', 'store_id'] as $needed) {
            if (! isset($s[$needed]) || trim((string) $s[$needed]) === '') {
                return null;
            }
        }

        return [
            'base_url' => rtrim((string) ($s['base_url'] ?? ''), '/'),
            'client_id' => (string) $s['client_id'],
            'client_secret' => (string) $s['client_secret'],
            'username' => (string) $s['username'],
            'password' => (string) $s['password'],
            'store_id' => (int) $s['store_id'],
        ];
    }

    private function requireCredentials(): array
    {
        return $this->credentials()
            ?? throw new CourierCallException('Pathao is not configured.', null, CourierCallException::NOT_CREATED);
    }

    /** Pathao validation errors are { message, errors: { field: [text] } }: field text only, never the request. */
    private function describeFailure(int $status, mixed $body): string
    {
        $parts = [];
        $errors = is_array($body) ? ($body['errors'] ?? null) : null;
        if (is_array($errors)) {
            foreach ($errors as $messages) {
                foreach ((array) $messages as $m) {
                    if (is_string($m)) {
                        $parts[] = $m;
                    }
                }
            }
        }
        if ($parts === [] && is_array($body) && is_string($body['message'] ?? null)) {
            $parts[] = $body['message'];
        }
        $detail = mb_substr(trim(implode(' ', $parts)), 0, 200);

        return $detail !== '' ? "Pathao rejected the request: {$detail}" : "Pathao request failed (HTTP {$status}).";
    }

    /** @return array{status: int, json: mixed} */
    private function call(array $c, string $method, string $path, array $headers, ?array $body = null): array
    {
        return $this->send('Pathao', $method, $c['base_url'].self::API.$path, ['Accept' => 'application/json'] + $headers, $body);
    }

    /** Authenticated call; re-issues the token once on 401. Never retries any other failure. */
    private function authed(array $c, string $method, string $path, ?array $body = null): array
    {
        $token = $this->token($c);
        $res = $this->call($c, $method, $path, ['Authorization' => 'Bearer '.$token], $body);
        if ($res['status'] === 401) {
            $res = $this->call($c, $method, $path, ['Authorization' => 'Bearer '.$this->token($c, $token)], $body);
        }

        return $res;
    }

    /** The cached token, or one issued under a lock so concurrent requests share a single token request. */
    private function token(array $c, ?string $staleToken = null): string
    {
        $cached = $this->cachedToken();
        if ($cached !== null && $cached['value'] !== $staleToken) {
            return $cached['value'];
        }

        try {
            return Cache::lock(self::TOKEN_LOCK, 20)->block(10, function () use ($c, $staleToken): string {
                // Another request may have issued a fresh token while this one waited for the lock.
                $now = $this->cachedToken();
                if ($now !== null && $now['value'] !== $staleToken) {
                    return $now['value'];
                }

                return $this->issueToken($c, $now)['value'];
            });
        } catch (LockTimeoutException) {
            throw new CourierCallException('Pathao could not be reached.', null, CourierCallException::NOT_CREATED);
        }
    }

    /** @return array{value: string, refresh_token: ?string}|null null when absent or expired */
    private function cachedToken(): ?array
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);

        return is_array($cached) && isset($cached['value'], $cached['expires_at']) && $cached['expires_at'] > time() ? $cached : null;
    }

    /** Refresh grant first when a refresh token is held; the password grant is the fallback. */
    private function issueToken(array $c, ?array $previous): array
    {
        $refresh = $previous['refresh_token'] ?? (Cache::get(self::TOKEN_CACHE_KEY.':refresh') ?: null);
        if (is_string($refresh) && $refresh !== '') {
            try {
                return $this->requestToken($c, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
            } catch (CourierCallException) {
                // Refresh token expired or revoked: fall through to a fresh password grant.
            }
        }

        return $this->requestToken($c, ['grant_type' => 'password', 'username' => $c['username'], 'password' => $c['password']]);
    }

    private function requestToken(array $c, array $grant): array
    {
        try {
            ['status' => $status, 'json' => $json] = $this->call($c, 'POST', '/issue-token', [], [
                'client_id' => $c['client_id'],
                'client_secret' => $c['client_secret'],
            ] + $grant);
        } catch (CourierCallException) {
            // No order request has been sent yet, so no parcel can exist.
            throw new CourierCallException('Pathao could not be reached.', null, CourierCallException::NOT_CREATED);
        }

        $access = data_get($json, 'access_token');
        if ($status !== 200 || ! is_string($access) || $access === '') {
            // Deliberately generic: the provider's text can name which credential was wrong.
            throw new CourierCallException('Pathao authentication failed. Check the courier credentials.', $status, CourierCallException::NOT_CREATED);
        }

        $ttl = (int) (is_numeric(data_get($json, 'expires_in')) && data_get($json, 'expires_in') > 0 ? data_get($json, 'expires_in') : 3600);
        $refresh = data_get($json, 'refresh_token');
        $token = [
            'value' => $access,
            'refresh_token' => is_string($refresh) && $refresh !== '' ? $refresh : null,
            'expires_at' => time() + max(60, $ttl - self::TOKEN_SAFETY_SECONDS),
        ];
        Cache::put(self::TOKEN_CACHE_KEY, $token, max(60, $ttl));
        if ($token['refresh_token'] !== null) {
            // Kept longer than the access token so the refresh grant can still be tried after it expires.
            Cache::put(self::TOKEN_CACHE_KEY.':refresh', $token['refresh_token'], 60 * 60 * 24 * 14);
        }

        return $token;
    }

    /** Most specific first; Pathao resolves city, zone and area from this text. */
    private function address(array $r): string
    {
        $parts = array_values(array_filter(array_map(
            fn ($p) => trim((string) $p),
            [$r['detailed_address'] ?? '', $r['ward_unit_name'] ?? '', $r['area_unit_name'] ?? '', $r['district'] ?? ''],
        ), fn ($p) => $p !== ''));

        $seen = [];
        $unique = [];
        foreach ($parts as $p) {
            if (! isset($seen[mb_strtolower($p)])) {
                $seen[mb_strtolower($p)] = true;
                $unique[] = $p;
            }
        }
        $address = mb_substr(implode(', ', $unique), 0, self::ADDRESS_MAX);
        if (mb_strlen($address) < self::ADDRESS_MIN) {
            throw new CourierCallException('The delivery address is too short for Pathao (minimum 10 characters).', null, CourierCallException::NOT_CREATED);
        }

        return $address;
    }

    private function fetchTracking(string $consignmentId): NormalizedTracking
    {
        $c = $this->requireCredentials();
        ['status' => $status, 'json' => $json] = $this->authed($c, 'GET', '/orders/'.rawurlencode($consignmentId).'/info');
        $data = data_get($json, 'data');
        if ($status !== 200 || ! is_array($data)) {
            throw new CourierCallException($this->describeFailure($status, $json), $status);
        }

        $normalized = self::mapStatus($data['order_status_slug'] ?? null);
        $merchant = $data['merchant_order_id'] ?? null;

        return new NormalizedTracking(
            $normalized,
            [['status' => $normalized, 'occurred_at' => $this->toIso($data['updated_at'] ?? null), 'description' => mb_substr((string) ($data['order_status'] ?? ''), 0, 120)]],
            null,
            null,
            is_string($merchant) && $merchant !== '' ? $merchant : null,
        );
    }
}
