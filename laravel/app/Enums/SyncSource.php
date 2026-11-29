<?php

namespace App\Enums;

/** shipment_sync_events.source: how a courier update arrived (spec 15). */
enum SyncSource: string
{
    case WEBHOOK = 'WEBHOOK';
    case POLL = 'POLL';
}
