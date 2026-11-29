<?php

namespace App\Enums;

/** courier_location_mappings.geo_level: which geography table geo_id points at. */
enum GeoLevel: string
{
    case DIVISION = 'DIVISION';
    case DISTRICT = 'DISTRICT';
    case UPAZILA = 'UPAZILA';
}
