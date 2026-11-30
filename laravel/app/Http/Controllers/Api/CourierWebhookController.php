<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Unauthorized;
use App\Exceptions\ValidationFailed;
use App\Http\Controllers\Controller;
use App\Models\Courier;
use App\Models\CourierWebhookDelivery;
use App\Services\Courier\Contracts\ReceivesWebhooks;
use App\Services\Courier\CourierRegistry;
use App\Services\Courier\CourierStatusSync;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * POST /api/webhooks/courier/{courierCode} (04-courier §4.6, 11-security §11.8).
 *
 * Public but not anonymous in effect: the provider's secret is verified over the raw body BEFORE the payload is parsed
 * or acted on, and an invalid one is a 401 that processes nothing. Accepted, duplicate, stale and unknown-shipment
 * updates all answer 200, so a provider is never encouraged to retry-storm because the platform correctly ignored a
 * repeat; the difference lives in shipment_sync_events.skip_reason, not in the status code.
 */
final class CourierWebhookController extends Controller
{
    public function __construct(
        private readonly CourierRegistry $registry,
        private readonly CourierStatusSync $sync,
    ) {}

    public function __invoke(Request $request, string $courierCode): JsonResponse
    {
        $code = strtoupper($courierCode);
        $courier = preg_match('/^[A-Z][A-Z0-9_]{1,31}$/', $code) === 1 ? Courier::query()->find($code) : null;
        $adapter = $courier === null ? null : $this->registry->get($courier->adapter_key);

        // An unknown or malformed courier, or one with no webhook, is accepted and ignored: no oracle for valid codes.
        if ($courier === null || ! $adapter instanceof ReceivesWebhooks) {
            return $this->accepted();
        }

        $raw = $request->getContent();
        $headers = $request->headers->all();

        try {
            $valid = $adapter->verifyWebhook($raw, $headers);
        } catch (Throwable) {
            $valid = false;
        }
        if (! $valid) {
            $this->audit($code, false, $raw, 401);
            throw new Unauthorized('Invalid webhook signature.');
        }

        try {
            $updates = $adapter->parseWebhook($courier->code, $raw, $headers);
        } catch (InvalidArgumentException) {
            $this->audit($code, true, $raw, 400);
            throw new ValidationFailed('The webhook payload could not be parsed.');
        }

        try {
            foreach ($updates as $update) {
                $this->sync->apply($update);
            }
        } catch (Throwable $e) {
            // An unexpected internal failure should be retried by the provider, so it is NOT a 200.
            $this->audit($code, true, $raw, 500);
            throw $e;
        }

        $this->audit($code, true, $raw, 200);

        return $this->accepted();
    }

    private function accepted(): JsonResponse
    {
        return ApiResponse::ok(['received' => true]);
    }

    /** A digest only: the body holds customer data and is never kept (database skill §4). */
    private function audit(string $code, bool $valid, string $raw, int $status): void
    {
        try {
            CourierWebhookDelivery::query()->create([
                'courier_code' => $code,
                'signature_valid' => $valid,
                'payload_digest' => hash('sha256', $raw),
                'http_status_returned' => $status,
            ]);
        } catch (Throwable $e) {
            // Auditing must never turn an accepted update into a failure.
            Log::error('failed to record courier webhook delivery', ['error' => $e->getMessage()]);
        }
    }
}
