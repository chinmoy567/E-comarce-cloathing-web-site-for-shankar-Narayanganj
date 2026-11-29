<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The courier registry rows, in their final legacy state (0014 + 0019 + 0027):
 * neither API offers a usable cancel endpoint, and only Steadfast can look a
 * parcel up by our order number. Idempotent: a code that already exists is left
 * as it is, so an admin's later settings (enabled, display order) survive a re-run.
 */
class CourierSeeder extends Seeder
{
    /** code => columns */
    public const COURIERS = [
        'PATHAO' => [
            'name' => 'Pathao',
            'adapter_key' => 'pathao',
            'display_order' => 10,
            'supports_cancel' => false,
            'supports_reference_lookup' => false,
        ],
        'STEADFAST' => [
            'name' => 'Steadfast',
            'adapter_key' => 'steadfast',
            'display_order' => 20,
            'supports_cancel' => false,
            'supports_reference_lookup' => true,
        ],
    ];

    public function run(): void
    {
        foreach (self::COURIERS as $code => $columns) {
            DB::table('couriers')->insertOrIgnore(['code' => $code] + $columns);
        }
    }
}
