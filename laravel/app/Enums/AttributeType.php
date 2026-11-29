<?php

namespace App\Enums;

/** product_attributes.type (05-admin-operations §5.1): size, colour, age group, other. */
enum AttributeType: string
{
    case SIZE = 'SIZE';
    case COLOUR = 'COLOUR';
    case AGE_GROUP = 'AGE_GROUP';
    case OTHER = 'OTHER';
}
