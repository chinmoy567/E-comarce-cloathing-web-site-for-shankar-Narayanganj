<?php

namespace App\Enums;

/** campaigns.status / homepage_sections.status. SCHEDULED and EXPIRED are computed labels, never stored. */
enum CmsStatus: string
{
    case DRAFT = 'DRAFT';
    case ACTIVE = 'ACTIVE';
    case DISABLED = 'DISABLED';
}
