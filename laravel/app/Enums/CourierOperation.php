<?php

namespace App\Enums;

/** courier_requests.operation: the provider call that was made (spec 14). */
enum CourierOperation: string
{
    case CREATE = 'CREATE';
    case DETAILS = 'DETAILS';
    case TRACK = 'TRACK';
    case CANCEL = 'CANCEL';
}
