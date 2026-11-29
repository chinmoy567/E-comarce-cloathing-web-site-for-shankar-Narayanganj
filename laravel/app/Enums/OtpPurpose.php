<?php

namespace App\Enums;

/** one_time_codes.purpose (02-customer §2.5 password recovery, §2.6 phone change). */
enum OtpPurpose: string
{
    case PASSWORD_RESET = 'PASSWORD_RESET';
    case PHONE_VERIFICATION = 'PHONE_VERIFICATION';
}
