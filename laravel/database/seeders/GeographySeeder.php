<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Loads the official Bangladesh geography (OCHA COD-AB v03, from BBS) from
 * database/data/geography/bd-adm-cod-v03.json. Port of the legacy
 * scripts/seedGeography.ts; see the dataset README for the source and why
 * Union/Ward (ADM4) is not included.
 *
 * Idempotent: every row is an upsert keyed on the official pcode, and the id is
 * never in the update list, so a second run renames in place and never
 * reassigns an id that customers or courier mappings already reference. One
 * transaction, and the row counts are verified before commit, so a partial
 * hierarchy is never visible.
 */
class GeographySeeder extends Seeder
{
    public const DATA_FILE = 'data/geography/bd-adm-cod-v03.json';

    /** @return array{divisions: int, districts: int, upazilas: int, version: string} */
    public function run(): array
    {
        $dataset = json_decode((string) file_get_contents(database_path(self::DATA_FILE)), true);

        if (empty($dataset['divisions']) || empty($dataset['districts']) || empty($dataset['upazilas'])) {
            throw new RuntimeException('Geography dataset is empty or malformed.');
        }

        return DB::transaction(function () use ($dataset) {
            $now = now()->format('Y-m-d H:i:s.u');

            DB::table('geo_divisions')->upsert(
                array_map(fn ($division) => [
                    'id' => (string) Str::uuid(),
                    'pcode' => $division['pcode'],
                    'name' => $division['name'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $dataset['divisions']),
                ['pcode'],
                ['name', 'updated_at'],
            );
            $divisionIds = DB::table('geo_divisions')->pluck('id', 'pcode');

            DB::table('geo_districts')->upsert(
                array_map(fn ($district) => [
                    'id' => (string) Str::uuid(),
                    'pcode' => $district['pcode'],
                    'name' => $district['name'],
                    'division_id' => $divisionIds[$district['division_pcode']] ?? throw new RuntimeException("Unknown division {$district['division_pcode']}."),
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $dataset['districts']),
                ['pcode'],
                ['name', 'division_id', 'updated_at'],
            );
            $districts = DB::table('geo_districts')->get(['id', 'pcode', 'division_id'])->keyBy('pcode');

            $upazilas = array_map(function ($upazila) use ($districts, $now) {
                $parent = $districts[$upazila['district_pcode']] ?? throw new RuntimeException("Unknown district {$upazila['district_pcode']}.");

                return [
                    'id' => (string) Str::uuid(),
                    'pcode' => $upazila['pcode'],
                    'name' => $upazila['name'],
                    'district_id' => $parent->id,
                    'division_id' => $parent->division_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }, $dataset['upazilas']);
            foreach (array_chunk($upazilas, 200) as $chunk) {
                DB::table('geo_upazilas')->upsert($chunk, ['pcode'], ['name', 'district_id', 'division_id', 'updated_at']);
            }

            $actual = [
                'divisions' => DB::table('geo_divisions')->count(),
                'districts' => DB::table('geo_districts')->count(),
                'upazilas' => DB::table('geo_upazilas')->count(),
            ];
            $expected = [
                'divisions' => count($dataset['divisions']),
                'districts' => count($dataset['districts']),
                'upazilas' => count($dataset['upazilas']),
            ];

            if ($actual !== $expected) {
                throw new RuntimeException('Geography seed mismatch: expected '.implode('/', $expected).', found '.implode('/', $actual).'.');
            }

            return $actual + ['version' => $dataset['source']['version'] ?? 'unknown'];
        });
    }
}
