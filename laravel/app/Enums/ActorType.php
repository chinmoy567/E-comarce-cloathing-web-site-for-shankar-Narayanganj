<?php

namespace App\Enums;

/** audit_logs.actor_type: a signed-in user, or the system (scheduler, courier sync). */
enum ActorType: string
{
    case USER = 'USER';
    case SYSTEM = 'SYSTEM';
}
