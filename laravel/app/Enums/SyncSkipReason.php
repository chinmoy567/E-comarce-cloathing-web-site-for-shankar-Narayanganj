<?php

namespace App\Enums;

/** shipment_sync_events.skip_reason: why a courier update was not applied (spec 15). */
enum SyncSkipReason: string
{
    case DUPLICATE = 'DUPLICATE';
    case STALE = 'STALE';
    case INVALID_TRANSITION = 'INVALID_TRANSITION';
    case UNKNOWN_SHIPMENT = 'UNKNOWN_SHIPMENT';
    case UNRECOGNIZED_STATUS = 'UNRECOGNIZED_STATUS';
}
