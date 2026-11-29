<?php

namespace App\Enums;

/** orders.payment_status (§5.21.2, §5.21.3). bKash uses PENDING_VERIFICATION / PAID_VERIFIED /
 * REJECTED, COD uses PENDING_COLLECTION / PAID_COLLECTED / REJECTED; the valid subset per
 * method is enforced by OrderStateMachine, not by the database. */
enum PaymentStatus: string
{
    case PENDING_VERIFICATION = 'PENDING_VERIFICATION';
    case PAID_VERIFIED = 'PAID_VERIFIED';
    case REJECTED = 'REJECTED';
    case PENDING_COLLECTION = 'PENDING_COLLECTION';
    case PAID_COLLECTED = 'PAID_COLLECTED';
}
