<?php

namespace App\Enums;

/**
 * shipments.shipment_status (07-order-state-machine §5.21.4). Independent of the
 * order status: the order stays PROCESSING while the parcel moves.
 */
enum ShipmentStatus: string
{
    case NOT_CREATED = 'NOT_CREATED';
    case CREATING = 'CREATING';
    case CREATED = 'CREATED';
    case SHIPPED = 'SHIPPED';
    case IN_TRANSIT = 'IN_TRANSIT';
    case OUT_FOR_DELIVERY = 'OUT_FOR_DELIVERY';
    case DELIVERED = 'DELIVERED';
    case CREATION_FAILED = 'CREATION_FAILED';
    case DELIVERY_FAILED = 'DELIVERY_FAILED';
    case RETURNED = 'RETURNED';

    /**
     * Progress ordinal, the same values as the shipments.status_sequence generated
     * column (spec 23 §4.4). A courier update whose ordinal is not ahead of the
     * current one is STALE (spec 15).
     */
    public function ordinal(): int
    {
        return match ($this) {
            self::NOT_CREATED => 0,
            self::CREATING, self::CREATION_FAILED => 1,
            self::CREATED => 2,
            self::SHIPPED => 3,
            self::IN_TRANSIT => 4,
            self::OUT_FOR_DELIVERY, self::DELIVERY_FAILED => 5,
            self::DELIVERED, self::RETURNED => 6,
        };
    }
}
