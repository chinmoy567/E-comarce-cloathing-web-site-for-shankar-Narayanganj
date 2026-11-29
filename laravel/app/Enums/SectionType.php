<?php

namespace App\Enums;

/** homepage_sections.section_type (13-homepage-cms §13.4). Immutable after creation. */
enum SectionType: string
{
    case HERO = 'HERO';
    case CATEGORY_GRID = 'CATEGORY_GRID';
    case PRODUCT_CAROUSEL = 'PRODUCT_CAROUSEL';
    case CAMPAIGN_BANNER = 'CAMPAIGN_BANNER';
    case PROMO_BANNER = 'PROMO_BANNER';
    case CUSTOM_CONTENT = 'CUSTOM_CONTENT';
}
