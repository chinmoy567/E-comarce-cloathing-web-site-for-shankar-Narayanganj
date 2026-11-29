<?php

namespace App\Services\LegacyImport;

use Illuminate\Support\Facades\DB;

/**
 * Column metadata of the target MySQL schema, read from information_schema once per run.
 * The import and the check both work from it, so they never disagree about what a column is.
 */
final class TableSchema
{
    /** @var array<string, array<string, array{type: string, generated: bool, scale: int}>> */
    private array $columns = [];

    /** @var array<string, list<string>> */
    private array $primaryKeys = [];

    /** @return array<string, array{type: string, generated: bool, scale: int}> */
    public function columns(string $table): array
    {
        if (! isset($this->columns[$table])) {
            $rows = DB::select(
                'SELECT COLUMN_NAME AS name, DATA_TYPE AS type, EXTRA AS extra, COALESCE(NUMERIC_SCALE, 0) AS scale
                   FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                  ORDER BY ORDINAL_POSITION',
                [$table],
            );

            if ($rows === []) {
                throw new ImportException("The table {$table} does not exist. Run php artisan migrate first.");
            }

            foreach ($rows as $row) {
                $this->columns[$table][$row->name] = [
                    'type' => strtolower($row->type),
                    // DEFAULT_GENERATED (a default expression) is writable; only computed columns are not.
                    'generated' => (bool) preg_match('/\b(VIRTUAL|STORED) GENERATED\b/i', (string) $row->extra),
                    'scale' => (int) $row->scale,
                ];
            }
        }

        return $this->columns[$table];
    }

    /** @return list<string> */
    public function primaryKey(string $table): array
    {
        return $this->primaryKeys[$table] ??= array_map(
            fn ($row) => $row->name,
            DB::select(
                "SELECT COLUMN_NAME AS name FROM information_schema.STATISTICS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'PRIMARY'
                  ORDER BY SEQ_IN_INDEX",
                [$table],
            ),
        );
    }
}
