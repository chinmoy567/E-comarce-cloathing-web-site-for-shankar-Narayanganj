<?php

namespace App\Services\Courier\Contracts;

use App\Services\Courier\Data\CourierStatusUpdate;

/**
 * Optional: an adapter whose provider documents a status webhook (04-courier §4.6, 11-security §11.8). A courier
 * without one (Pathao today) is tracked by polling only, and its webhook route answers like an unknown courier.
 */
interface ReceivesWebhooks
{
    /** True only when the provider's documented secret checks out over the raw request. Never throws. */
    public function verifyWebhook(string $rawBody, array $headers): bool;

    /**
     * Provider payload to the shared vocabulary. Only a delivery-status event yields an update; others return [].
     *
     * @return list<CourierStatusUpdate>
     *
     * @throws \InvalidArgumentException when the body is not a usable event
     */
    public function parseWebhook(string $courierCode, string $rawBody, array $headers): array;
}
