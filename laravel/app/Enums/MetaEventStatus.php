<?php

namespace App\Enums;

/** meta_event_log.status: the outcome of one Conversions API send (spec 18). */
enum MetaEventStatus: string
{
    case SENT = 'SENT';
    case FAILED = 'FAILED';
    case SKIPPED = 'SKIPPED';
}
