<?php

namespace App\Services\Courier\Adapters;

use App\Enums\ShipmentStatus;
use App\Enums\SyncSource;
use App\Services\Courier\Contracts\CourierAdapter;
use App\Services\Courier\Contracts\ReceivesWebhooks;
use App\Services\Courier\CourierCallException;
use App\Services\Courier\Data\CancelResult;
use App\Services\Courier\Data\CourierShipmentRequest;
use App\Services\Courier\Data\CourierShipmentResult;
use App\Services\Courier\Data\CourierStatusUpdate;
use App\Services\Courier\Data\NormalizedTracking;

/**
 * Steadfast Courier API adapter (04-courier §4.9), written against Steadfast's official merchant API guide:
 * base https://portal.packzy.com/api/v1, `Api-Key` and `Secret-Key` headers on every call, no login step.
 *
 * Endpoints used:
 *  - POST /create_order                             create a parcel (invoice = our order number)
 *  - GET  /status_with_return_status_by_cid/{cid}   status, including how far a return has got
 *  - GET  /trackings_by_invoice/{invoice}           find an existing parcel by order number
 * The bulk endpoints are unused: the CREATING lock books one parcel at a time.
 *
 * Deliberate limits, each from the documentation rather than assumed:
 *  - No cancel: the API has no cancel endpoint (only a return request, a different operation that can carry a fee), so
 *    cancelShipment reports "not cancelled" and the order cancellation is blocked until the parcel is cancelled in the
 *    merchant panel.
 *  - Statuses that need a person (partial delivery, exceptional, unknown) are never mapped to a shipment status.
 *    Polling raises them as an unrecognized-status error (recorded as the shipment's sync problem).
 *  - Location: Steadfast takes the address as text; no location ids are sent.
 *  - The status endpoints do not return the invoice, so getShipmentDetails cannot report a merchantReference.
 *
 * Duplicate safety: Steadfast refuses an invoice it has already booked, so a retry after an unknown outcome cannot
 * create a second parcel. When it says the invoice exists, the existing parcel is looked up by invoice and adopted.
 *
 * The webhook (spec 15): `Authorization: Bearer <token>` compared in constant time with STEADFAST_WEBHOOK_TOKEN, and an
 * `X-Signature` (hex HMAC-SHA256 of the raw body keyed by the same token) must match as well. Credentials come from .env only and never appear in a message.
 */
final class SteadfastAdapter implements CourierAdapter, ReceivesWebhooks
{
    use SendsProviderRequests;

    public const KEY = 'steadfast';

    // Documented storage limits (Steadfast truncates rather than refuses; we cut first so we know what was sent).
    private const INVOICE_MAX = 100;

    private const NAME_MAX = 100;

    private const ADDRESS_MAX = 490;

    private const NOTE_MAX = 480;

    private const ITEM_DESCRIPTION_MAX = 255;

    private const COD_MAX = 1_000_000;

    /**
     * Steadfast delivery and return status to the shared vocabulary. `*_approval_pending` is the rider's word only
     * ("do not settle your books on it"), so it is shown as out for delivery and never cascades the order.
     *
     * @var array<string, ShipmentStatus>
     */
    public const STATUS_MAP = [
        'in_review' => ShipmentStatus::CREATED,
        'pending' => ShipmentStatus::CREATED,
        'delivered_approval_pending' => ShipmentStatus::OUT_FOR_DELIVERY,
        'partial_delivered_approval_pending' => ShipmentStatus::OUT_FOR_DELIVERY,
        'cancelled_approval_pending' => ShipmentStatus::OUT_FOR_DELIVERY,
        'unknown_approval_pending' => ShipmentStatus::OUT_FOR_DELIVERY,
        'delivered' => ShipmentStatus::DELIVERED,
        'hold' => ShipmentStatus::DELIVERY_FAILED,
        'cancelled' => ShipmentStatus::DELIVERY_FAILED,
        'cancelled_return_proccessing' => ShipmentStatus::DELIVERY_FAILED,
        'cancelled_return_processing' => ShipmentStatus::DELIVERY_FAILED,
        'cancelled_return_rider_assigned' => ShipmentStatus::DELIVERY_FAILED,
        'cancelled_return_received' => ShipmentStatus::RETURNED,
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
        $body = $this->createOrderBody($request);
        ['status' => $status, 'json' => $json] = $this->call('POST', '/create_order', $body);

        $id = $this->idOf(data_get($json, 'consignment.consignment_id'));
        if ($status === 200 && $id !== null) {
            $link = data_get($json, 'consignment.tracking_link');

            return new CourierShipmentResult($id, is_string($link) && str_starts_with($link, 'https://') ? $link : null, $id);
        }

        if ($this->isDuplicateInvoice($json)) {
            // This invoice is our order number, so the parcel Steadfast already holds is this order's.
            $existing = null;
            try {
                $existing = $this->lookupByInvoice($body['invoice']);
            } catch (CourierCallException) {
                $existing = null;
            }
            if ($existing !== null) {
                return $existing;
            }
            throw new CourierCallException(
                'Steadfast already has a parcel for this order number. Link that consignment instead of creating a new one.',
                $status,
                CourierCallException::UNKNOWN,
            );
        }

        // A 200 without a consignment id is a malformed success: the parcel may exist.
        throw new CourierCallException($this->describeFailure($status, $json), $status, $status === 200 ? CourierCallException::UNKNOWN : null);
    }

    public function findShipmentByReference(string $orderReference, array $config = []): ?CourierShipmentResult
    {
        return $this->lookupByInvoice($orderReference);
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
        return new CancelResult(false, 'Steadfast has no cancel API. Cancel the parcel from the Steadfast merchant panel, then cancel the order.');
    }

    /**
     * Steadfast status to a shared status, or an "attention" message when a person must look. Exposed so the webhook
     * (spec 15) classifies exactly like polling does.
     *
     * @return array{status: ?ShipmentStatus, attention: ?string}
     */
    public static function classifyStatus(mixed $raw): array
    {
        $key = is_string($raw) ? strtolower(preg_replace('/[-\s]+/', '_', trim($raw)) ?? '') : '';
        if (isset(self::STATUS_MAP[$key])) {
            return ['status' => self::STATUS_MAP[$key], 'attention' => null];
        }
        if (str_starts_with($key, 'partial_delivered')) {
            return ['status' => null, 'attention' => 'Steadfast reports a partial delivery. Check the parcel in the Steadfast panel and update this order by hand.'];
        }
        if ($key === 'exceptional') {
            return ['status' => null, 'attention' => 'Steadfast reports this parcel as exceptional (lost, damaged or off the normal path). Contact Steadfast support.'];
        }
        if ($key === 'unknown') {
            return ['status' => null, 'attention' => 'Steadfast reports this parcel status as unknown. Check it in the Steadfast panel.'];
        }
        $shown = substr((string) preg_replace('/[^a-z0-9_]/', '', $key), 0, 40) ?: 'empty';

        return ['status' => null, 'attention' => "Steadfast returned a status this platform does not recognise ({$shown})."];
    }

    /** Polling form: a status, or an unrecognized-status error that the poller flags as a sync problem. */
    public static function mapStatus(mixed $raw): ShipmentStatus
    {
        $c = self::classifyStatus($raw);
        if ($c['status'] === null) {
            throw new CourierCallException((string) $c['attention'], null, null, true);
        }

        return $c['status'];
    }

    /** @return array<string, mixed> */
    public function createOrderBody(CourierShipmentRequest $request): array
    {
        $invoice = trim($request->orderReference);
        if (! preg_match('/^[A-Za-z0-9_-]+$/', $invoice) || strlen($invoice) > self::INVOICE_MAX) {
            throw new CourierCallException('The order number cannot be used as a Steadfast invoice (letters, digits, - and _ only).', null, CourierCallException::NOT_CREATED);
        }
        $name = $this->clean((string) $request->recipient['name'], self::NAME_MAX);
        if ($name === '') {
            throw new CourierCallException('The recipient name is empty.', null, CourierCallException::NOT_CREATED);
        }
        $cod = max(0, (int) round((float) $request->codAmount));
        if ($cod > self::COD_MAX) {
            throw new CourierCallException("The cash-on-delivery amount is above Steadfast's 1,000,000 BDT limit.", null, CourierCallException::NOT_CREATED);
        }

        $quantity = array_sum(array_column($request->items, 'quantity'));
        $description = $this->clean(implode(', ', array_map(fn ($i) => "{$i['name']} x{$i['quantity']}", $request->items)), self::ITEM_DESCRIPTION_MAX);
        $note = $request->deliveryInstructions ? $this->clean($request->deliveryInstructions, self::NOTE_MAX) : '';

        return array_filter([
            'invoice' => $invoice,
            'recipient_name' => $name,
            'recipient_phone' => CourierPhone::normalize((string) $request->recipient['phone']),
            'recipient_address' => $this->address($request->recipient),
            // Whole taka; 0 for a prepaid bKash order so the customer is never charged twice (§4.4).
            'cod_amount' => $cod,
            'note' => $note,
            'item_description' => $description,
            'total_lot' => max(1, $quantity),
            'delivery_type' => 0, // home delivery
        ], fn ($v) => $v !== '');
    }

    // ---- internals ---------------------------------------------------------------------------------------------

    /** @return array{base_url: string, api_key: string, secret_key: string}|null */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        $token = (string) config('services.steadfast.webhook_token');
        if ($token === '') {
            return false;
        }
        $value = $this->header($headers, 'authorization');
        if (! hash_equals('Bearer '.$token, $value)) {
            return false;
        }
        $signature = $this->header($headers, 'x-signature');

        return $signature !== '' && hash_equals(hash_hmac('sha256', $rawBody, $token), strtolower(trim($signature)));
    }

    public function parseWebhook(string $courierCode, string $rawBody, array $headers): array
    {
        $event = json_decode($rawBody, true);
        if (! is_array($event) || array_is_list($event)) {
            throw new \InvalidArgumentException('Webhook body is not an object.');
        }
        // Only delivery_status carries a parcel status; every other event is acknowledged and ignored.
        if (($event['notification_type'] ?? null) !== 'delivery_status') {
            return [];
        }
        $id = $this->idOf($event['consignment_id'] ?? null);
        if ($id === null) {
            throw new \InvalidArgumentException('delivery_status event without consignment_id.');
        }
        $occurredAt = $this->toIso($event['updated_at'] ?? null);
        $key = trim($this->header($headers, 'idempotency-key'));
        $eventId = $key !== '' ? mb_substr($key, 0, 200) : $id.'|'.(string) ($event['status'] ?? '').'|'.($occurredAt ?? '');
        $c = self::classifyStatus($event['status'] ?? null);

        return [new CourierStatusUpdate($courierCode, $id, $c['status'], SyncSource::WEBHOOK, $eventId, $occurredAt, $c['attention'])];
    }

    /** @param array<string, mixed> $headers lower-case names, as Symfony's HeaderBag::all() gives them */
    private function header(array $headers, string $name): string
    {
        $v = $headers[$name] ?? '';

        return (string) (is_array($v) ? ($v[0] ?? '') : $v);
    }

    private function credentials(): ?array
    {
        $s = (array) config('services.steadfast', []);
        if (trim((string) ($s['api_key'] ?? '')) === '' || trim((string) ($s['secret_key'] ?? '')) === '') {
            return null;
        }

        return ['base_url' => rtrim((string) ($s['base_url'] ?? ''), '/'), 'api_key' => (string) $s['api_key'], 'secret_key' => (string) $s['secret_key']];
    }

    /** @return array{status: int, json: mixed} */
    private function call(string $method, string $path, ?array $body = null): array
    {
        $c = $this->credentials()
            ?? throw new CourierCallException('Steadfast is not configured.', null, CourierCallException::NOT_CREATED);

        $res = $this->send('Steadfast', $method, $c['base_url'].$path, [
            'Accept' => 'application/json',
            'Api-Key' => $c['api_key'],
            'Secret-Key' => $c['secret_key'],
        ], $body);

        // Some endpoints report failure inside an HTTP 200, so the body's own status wins when present.
        $inner = is_array($res['json']) ? ($res['json']['status'] ?? null) : null;
        if ($res['status'] === 200 && is_int($inner) && $inner >= 400) {
            $res['status'] = $inner;
        }

        return $res;
    }

    private function clean(string $value, int $max): string
    {
        // Steadfast strips these characters from names, addresses and notes; replace them up front.
        $value = preg_replace('/[{};<>$]/', ' ', $value) ?? '';

        return mb_substr(trim(preg_replace('/\s+/', ' ', $value) ?? ''), 0, $max);
    }

    /** Most specific first; Steadfast reads the area from this text. */
    private function address(array $r): string
    {
        $parts = array_values(array_filter(array_map(
            fn ($p) => trim((string) $p),
            [$r['detailed_address'] ?? '', $r['ward_unit_name'] ?? '', $r['area_unit_name'] ?? '', $r['district'] ?? '', $r['postal_code'] ?? ''],
        ), fn ($p) => $p !== ''));

        $seen = [];
        $unique = [];
        foreach ($parts as $p) {
            if (! isset($seen[mb_strtolower($p)])) {
                $seen[mb_strtolower($p)] = true;
                $unique[] = $p;
            }
        }
        $address = $this->clean(implode(', ', $unique), self::ADDRESS_MAX);
        if ($address === '') {
            throw new CourierCallException('The delivery address is empty.', null, CourierCallException::NOT_CREATED);
        }

        return $address;
    }

    private function idOf(mixed $value): ?string
    {
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** Collects provider error text (errors, error or message). Never the request. */
    private function failureDetail(mixed $body): string
    {
        $parts = [];
        $take = function ($v) use (&$take, &$parts): void {
            if (is_string($v)) {
                $parts[] = $v;
            } elseif (is_array($v)) {
                array_walk($v, fn ($x) => $take($x));
            }
        };
        if (is_array($body)) {
            $take($body['errors'] ?? null);
            $take($body['error'] ?? null);
            if ($parts === []) {
                $take($body['message'] ?? null);
            }
        }

        return mb_substr(trim(preg_replace('/\s+/', ' ', implode(' ', $parts)) ?? ''), 0, 200);
    }

    private function describeFailure(int $status, mixed $body): string
    {
        // Steadfast answers 401 both for wrong keys and for a parcel this account does not own.
        return match (true) {
            $status === 401 => 'Steadfast refused access: the API keys are wrong, or this parcel does not belong to this Steadfast account.',
            $status === 403 => 'Steadfast refused the request: the merchant account is inactive or needs its KYC details resubmitted.',
            $status === 429 => 'Steadfast is rate-limiting requests. Wait a few minutes before trying again.',
            default => ($detail = $this->failureDetail($body)) !== ''
                ? "Steadfast rejected the request: {$detail}"
                : "Steadfast request failed (HTTP {$status}).",
        };
    }

    private function isDuplicateInvoice(mixed $json): bool
    {
        return str_contains(strtoupper((string) json_encode($json ?? '')), 'INVOICE_ALREADY_EXISTS')
            || (bool) preg_match('/invoice[^"]*already (exists|been taken|used)/i', $this->failureDetail($json));
    }

    private function lookupByInvoice(string $invoice): ?CourierShipmentResult
    {
        ['status' => $status, 'json' => $json] = $this->call('GET', '/trackings_by_invoice/'.rawurlencode($invoice));

        // Live-verified: an invoice this account never booked answers 401, the same as wrong keys. Treating it as
        // "not found" is safe: the create that follows fails with 401 on wrong keys, and Steadfast refuses a repeated
        // invoice, so no duplicate can result.
        if ($status === 404 || $status === 401) {
            return null;
        }
        if ($status !== 200) {
            throw new CourierCallException($this->describeFailure($status, $json), $status);
        }
        $rows = is_array($json) ? ($json['tracking'] ?? null) : null;
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = $this->idOf(is_array($row) ? ($row['consignment_id'] ?? null) : null);
            if ($id !== null) {
                return new CourierShipmentResult($id, null, $id);
            }
        }

        return null;
    }

    private function fetchTracking(string $consignmentId): NormalizedTracking
    {
        ['status' => $status, 'json' => $json] = $this->call('GET', '/status_with_return_status_by_cid/'.rawurlencode($consignmentId));
        $raw = is_array($json) ? ($json['delivery_status'] ?? null) : null;
        if ($status !== 200 || $raw === null) {
            throw new CourierCallException($this->describeFailure($status, $json), $status);
        }

        $normalized = self::mapStatus($raw);

        return new NormalizedTracking(
            $normalized,
            [['status' => $normalized, 'occurred_at' => null, 'description' => mb_substr(str_replace('_', ' ', (string) $raw), 0, 120)]],
        );
    }
}
