<?php

namespace App\Services\LegacyImport;

use App\Models\MetaPixel;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * `php artisan legacy:import` (spec 23 §5.3). Copies an export into a freshly migrated MySQL
 * database: batches of 500, FK checks on the whole time, nothing transformed except the
 * mechanical conversions. It only ever reads the export; the old Supabase data is not touched.
 *
 * The whole table load is one transaction, with a savepoint per table, so a bad row leaves the
 * database as it was. Files are copied after the commit.
 */
final class LegacyImporter
{
    private const BATCH = 500;

    private TableSchema $schema;

    private ?LegacySecretBox $secretBox = null;

    /** @var Closure(string): void */
    private Closure $log;

    /** @param ?Closure(string): void $log */
    public function __construct(?Closure $log = null)
    {
        $this->schema = new TableSchema;
        $this->log = $log ?? static function (string $line): void {};
    }

    /**
     * @return array{tables: array<string, int>, files: int}
     */
    public function run(string $path, bool $withFiles = true, bool $dropTotalCheck = false): array
    {
        $export = new ExportReader($path);
        $tables = $export->tables();

        $this->assertFreshDatabase();
        $this->assertColumnsKnown($export, $tables);
        $this->assertCountsMatchManifest($export, $tables);
        $this->prepareSecrets($export, $tables);

        $files = $withFiles ? $this->checkFiles($export) : [];
        $this->guardOrderTotals($export, $tables, $dropTotalCheck);

        $imported = DB::transaction(function () use ($export, $tables) {
            $this->clearSeededReferenceRows();

            $imported = [];
            foreach ($tables as $table) {
                $imported[$table] = DB::transaction(fn () => $this->importTable($export, $table));
                ($this->log)(sprintf('  %-32s %d rows', $table, $imported[$table]));
            }

            return $imported;
        });

        $copied = $withFiles ? $this->copyFiles($files) : 0;

        return ['tables' => $imported, 'files' => $copied];
    }

    // ---- Checks before anything is written -------------------------------------------------

    private function assertFreshDatabase(): void
    {
        $dirty = [];

        foreach (LegacyTables::mustBeEmpty() as $table) {
            if (DB::table($table)->exists()) {
                $dirty[] = $table;
            }
        }

        if ($dirty !== []) {
            throw new ImportException(
                'The database is not empty ('.implode(', ', array_slice($dirty, 0, 5)).'). '
                .'Import into a fresh one: php artisan migrate:fresh --seed.'
            );
        }
    }

    /** @param list<string> $tables */
    private function assertColumnsKnown(ExportReader $export, array $tables): void
    {
        foreach ($tables as $table) {
            $unknown = array_diff($export->header($table), array_keys($this->schema->columns($table)));

            if ($unknown !== []) {
                throw new ImportException("{$table}.csv has columns the MySQL table does not: ".implode(', ', $unknown).'.');
            }
        }
    }

    /** @param list<string> $tables */
    private function assertCountsMatchManifest(ExportReader $export, array $tables): void
    {
        $manifest = $export->manifest()['tables'];

        foreach ($tables as $table) {
            $count = 0;
            foreach ($export->rows($table) as $_) {
                $count++;
            }

            if ($count !== $manifest[$table]['rows']) {
                throw new ImportException("{$table}.csv has {$count} rows but the manifest says {$manifest[$table]['rows']}.");
            }
        }
    }

    /** @param list<string> $tables */
    private function prepareSecrets(ExportReader $export, array $tables): void
    {
        if (! in_array('meta_pixels', $tables, true)) {
            return;
        }

        foreach ($export->rows('meta_pixels') as $row) {
            if (($row['access_token_ciphertext'] ?? null) !== null) {
                $this->secretBox = new LegacySecretBox(config('legacy.meta_token_encryption_key'));

                return;
            }
        }
    }

    /**
     * Every stored file named by storage_objects must be in the export with the recorded size and
     * SHA-256 (§5.2 step 5), before the first row is written.
     *
     * @return list<array{from: string, disk: string, path: string}>
     */
    private function checkFiles(ExportReader $export): array
    {
        $files = [];
        $problems = [];

        if (! is_file($export->csvPath('storage_objects'))) {
            return [];
        }

        foreach ($export->rows('storage_objects') as $row) {
            if ($row['deleted_at'] !== null) {
                continue; // removed from storage on purpose
            }

            $from = $export->filePath($row['bucket'], $row['object_path']);

            if (! is_file($from)) {
                $problems[] = "missing file {$row['bucket']}/{$row['object_path']}";
            } elseif (filesize($from) !== (int) $row['byte_size'] || hash_file('sha256', $from) !== strtolower($row['checksum_sha256'])) {
                $problems[] = "size or checksum differs for {$row['bucket']}/{$row['object_path']}";
            } else {
                $files[] = [
                    'from' => $from,
                    'disk' => config('legacy.disks')[LegacyValues::bucketLabel($row['visibility'])],
                    'path' => $row['object_path'],
                ];
            }
        }

        if ($problems !== []) {
            throw new ImportException('Stored files do not match the export: '.implode('; ', array_slice($problems, 0, 10))
                .(count($problems) > 10 ? '; and '.(count($problems) - 10).' more.' : '.').' Use --skip-files to import rows only.');
        }

        return $files;
    }

    /**
     * orders_total_composition_check was NOT VALID in PostgreSQL, so old rows can fail it
     * (§4.3). They are listed for the owner; the CHECK is dropped only when asked.
     *
     * @param  list<string>  $tables
     */
    private function guardOrderTotals(ExportReader $export, array $tables, bool $dropTotalCheck): void
    {
        if (! in_array('orders', $tables, true)) {
            return;
        }

        $failing = [];
        foreach ($export->rows('orders') as $row) {
            $expected = bcadd(bcsub($row['subtotal'], $row['discount_amount'] ?? '0', 2), $row['shipping_amount'], 2);
            if (bccomp($expected, $row['total_amount'], 2) !== 0) {
                $failing[] = $row['order_number'];
            }
        }

        if ($failing === []) {
            return;
        }

        $list = implode(', ', array_slice($failing, 0, 20)).(count($failing) > 20 ? ' and '.(count($failing) - 20).' more' : '');

        if (! $dropTotalCheck) {
            throw new ImportException(
                count($failing)." order(s) do not satisfy total = subtotal - discount + shipping: {$list}. "
                .'Show the list to the owner. To import them anyway, run again with --drop-total-check '
                .'(spec 23 §4.3 drops the CHECK; the service still computes totals that way).'
            );
        }

        ($this->log)("  dropping orders_total_composition_check: {$list} do not satisfy it");
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_total_composition_check');
    }

    // ---- Writing ---------------------------------------------------------------------------

    /** Rows `migrate` / `migrate --seed` put in that the export replaces (ids differ from legacy). */
    private function clearSeededReferenceRows(): void
    {
        foreach (LegacyTables::REPLACE as $table) {
            DB::table($table)->delete();
        }
    }

    private function importTable(ExportReader $export, string $table): int
    {
        $columns = $this->schema->columns($table);
        $deferred = LegacyTables::DEFERRED_REFERENCES[$table] ?? [];
        $primary = $this->schema->primaryKey($table);
        $upsertKey = LegacyTables::UPSERT[$table] ?? null;

        $batch = [];
        $later = [];
        $total = 0;

        $flush = function () use (&$batch, $table, $upsertKey): void {
            if ($batch === []) {
                return;
            }

            if ($upsertKey !== null) {
                DB::table($table)->upsert($batch, [$upsertKey], array_values(array_diff(array_keys($batch[0]), [$upsertKey])));
            } else {
                DB::table($table)->insert($batch);
            }

            $batch = [];
        };

        foreach ($export->rows($table) as $line => $row) {
            $out = [];

            foreach ($row as $name => $value) {
                if ($columns[$name]['generated']) {
                    continue; // MySQL computes it (§4.2)
                }

                $out[$name] = $this->convert($table, $name, $value, $columns[$name]['type'], $row, $line);
            }

            foreach ($deferred as $column) {
                if (($out[$column] ?? null) !== null) {
                    $later[] = [array_intersect_key($out, array_flip($primary)), $column, $out[$column], $out['updated_at'] ?? null];
                    $out[$column] = null;
                }
            }

            $batch[] = $out;
            $total++;

            if (count($batch) >= self::BATCH) {
                $flush();
            }
        }

        $flush();

        foreach ($later as [$key, $column, $value, $updatedAt]) {
            // updated_at is ON UPDATE CURRENT_TIMESTAMP: set it back to the exported value.
            DB::table($table)->where($key)->update(
                [$column => $value] + (isset($columns['updated_at']) ? ['updated_at' => $updatedAt] : [])
            );
        }

        return $total;
    }

    /** @param array<string, ?string> $row */
    private function convert(string $table, string $column, ?string $value, string $type, array $row, int $line): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($table === 'users' && $column === 'password_hash') {
            return LegacyValues::passwordHash($value);
        }

        if ($table === 'storage_objects' && $column === 'bucket') {
            return LegacyValues::bucketLabel($row['visibility']);
        }

        if ($table === 'meta_pixels' && $column === 'access_token_ciphertext') {
            $plain = $this->secretBox->decrypt($value, 'meta_pixels:'.$row['id']);

            // Saved through the model, so the `encrypted` cast seals it with APP_KEY.
            $pixel = new MetaPixel;
            $pixel->access_token_ciphertext = $plain;

            return $pixel->getAttributes()['access_token_ciphertext'];
        }

        if ($type === 'json') {
            json_decode($value);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new ImportException("{$table}.csv row {$line}: column {$column} is not valid JSON.");
            }

            return $value;
        }

        if ($type === 'tinyint') {
            return LegacyValues::boolean($value);
        }

        return $value;
    }

    // ---- Files -----------------------------------------------------------------------------

    /** @param list<array{from: string, disk: string, path: string}> $files */
    private function copyFiles(array $files): int
    {
        foreach ($files as $file) {
            $stream = fopen($file['from'], 'rb');
            Storage::disk($file['disk'])->put($file['path'], $stream);
            fclose($stream);
        }

        return count($files);
    }
}
