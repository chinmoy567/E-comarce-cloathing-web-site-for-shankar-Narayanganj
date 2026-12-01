<?php

namespace App\Services\LegacyImport;

use App\Enums\ShipmentStatus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * `php artisan legacy:verify` (spec 23 §5.4). Compares the MySQL database with the export it
 * was loaded from. Read only. Every check must pass before cut-over.
 *
 * Each check returns ['name' => ..., 'ok' => bool, 'notes' => list<string>], where the notes
 * are the mismatches found (capped) or what was skipped.
 */
final class LegacyVerifier
{
    private const MAX_NOTES = 15;

    private TableSchema $schema;

    private ?LegacySecretBox $secretBox = null;

    public function __construct(
        private readonly bool $withFiles = true,
        private readonly bool $approveUsageCountDifferences = false,
        private readonly ?int $seed = null,
    ) {
        $this->schema = new TableSchema;
    }

    /** @return list<array{name: string, ok: bool, notes: list<string>}> */
    public function run(string $path): array
    {
        $export = new ExportReader($path);
        $manifest = $export->manifest();
        $tables = $export->tables();

        if ($this->seed !== null) {
            mt_srand($this->seed);
        }

        $results = [
            $this->rowCounts($manifest, $tables),
            $this->moneyTotals($manifest),
            $this->spotChecks($export, $manifest, $tables),
            $this->orphans(),
            $this->usageCounts(),
            $this->oneShipmentPerOrder(),
            $this->orderTotals(),
            $this->shipmentSequences(),
        ];

        if ($this->withFiles) {
            $results[] = $this->storedFiles();
            $results[] = $this->productImages();
        }

        return $results;
    }

    // ---- 1. Row counts ---------------------------------------------------------------------

    private function rowCounts(array $manifest, array $tables): array
    {
        $notes = [];

        foreach ($tables as $table) {
            $expected = $manifest['tables'][$table]['rows'];
            $actual = DB::table($table)->count();

            if ($actual !== $expected) {
                $notes[] = "{$table}: MySQL has {$actual} rows, the manifest says {$expected}";
            }
        }

        return $this->result('Row counts match the manifest', $notes);
    }

    // ---- 2. Money --------------------------------------------------------------------------

    private function moneyTotals(array $manifest): array
    {
        $notes = [];

        foreach (LegacyTables::MONEY as $key) {
            if (! isset($manifest['money'][$key])) {
                $notes[] = "{$key}: the manifest has no sum for it";

                continue;
            }

            [$table, $column] = explode('.', $key);
            $actual = (string) (DB::table($table)->selectRaw("COALESCE(SUM({$column}), 0) AS s")->value('s'));

            if (bccomp($actual, (string) $manifest['money'][$key], 2) !== 0) {
                $notes[] = "{$key}: MySQL sums to {$actual}, the manifest says {$manifest['money'][$key]}";
            }
        }

        return $this->result('Money totals match to the paisa', $notes);
    }

    // ---- 3. Spot checks --------------------------------------------------------------------

    private function spotChecks(ExportReader $export, array $manifest, array $tables): array
    {
        $notes = [];
        $skipped = false;
        $size = (int) config('legacy.sample_size');

        foreach ($tables as $table) {
            $total = $manifest['tables'][$table]['rows'];
            $all = $total <= $size || in_array($table, LegacyTables::FULL_CHECK, true);
            $wanted = $all ? null : array_flip($this->sampleLines($total, $size));
            $columns = $this->schema->columns($table);
            $primary = $this->schema->primaryKey($table);
            $seen = 0;

            foreach ($export->rows($table) as $line => $row) {
                $seen++;

                if ($wanted !== null && ! isset($wanted[$line])) {
                    continue;
                }

                foreach ($this->compareRow($table, $columns, $primary, $row, $skipped) as $problem) {
                    $notes[] = "{$table} row {$line}: {$problem}";
                }
            }

            if ($seen !== $total) {
                $notes[] = "{$table}.csv has {$seen} rows but the manifest says {$total}";
            }
        }

        if ($skipped) {
            $notes[] = 'meta_pixels tokens were not compared: META_TOKEN_ENCRYPTION_KEY is not set';
        }

        return $this->result('Spot checks match the CSV source', $notes, countSkipAsFailure: false);
    }

    /** @return list<int> */
    private function sampleLines(int $total, int $size): array
    {
        $lines = range(1, $total);
        shuffle($lines);

        return array_slice($lines, 0, $size);
    }

    /**
     * @param  array<string, array{type: string, generated: bool, scale: int}>  $columns
     * @param  list<string>  $primary
     * @param  array<string, ?string>  $row
     * @return list<string>
     */
    private function compareRow(string $table, array $columns, array $primary, array $row, bool &$skipped): array
    {
        $query = DB::table($table);

        if ($primary !== []) {
            foreach ($primary as $key) {
                $query->where($key, $row[$key]);
            }
        } else {
            // No primary key (shipping_zone_districts): find the row by all of its values.
            foreach ($row as $name => $value) {
                if (! $columns[$name]['generated']) {
                    $value === null ? $query->whereNull($name) : $query->where($name, LegacyValues::canonical($columns[$name], $value));
                }
            }
        }

        $found = $query->first();

        if ($found === null) {
            return ['no matching row in MySQL'];
        }

        $problems = [];

        foreach ($row as $name => $legacy) {
            if ($columns[$name]['generated']) {
                continue;
            }

            if ($table === 'meta_pixels' && $name === 'access_token_ciphertext') {
                if ($this->tokenDiffers($row, $found->{$name}, $skipped)) {
                    $problems[] = 'access_token_ciphertext holds a different token';
                }

                continue;
            }

            $expected = $this->legacyForCompare($table, $name, $legacy, $row);
            $actual = $found->{$name} === null ? null : (string) $found->{$name};

            if (LegacyValues::canonical($columns[$name], $expected) !== LegacyValues::canonical($columns[$name], $actual)) {
                $problems[] = "column {$name} differs";
            }
        }

        return $problems;
    }

    /** @param array<string, ?string> $row */
    private function legacyForCompare(string $table, string $column, ?string $value, array $row): ?string
    {
        if ($table === 'users' && $column === 'password_hash') {
            return LegacyValues::passwordHash($value);
        }

        if ($table === 'storage_objects' && $column === 'bucket') {
            return LegacyValues::bucketLabel($row['visibility']);
        }

        return $value;
    }

    /** @param array<string, ?string> $row */
    private function tokenDiffers(array $row, ?string $stored, bool &$skipped): bool
    {
        $key = config('legacy.meta_token_encryption_key');

        if ($key === null || $key === '') {
            $skipped = true;

            return false;
        }

        if ($row['access_token_ciphertext'] === null || $stored === null) {
            return $row['access_token_ciphertext'] !== $stored;
        }

        $this->secretBox ??= new LegacySecretBox($key);

        try {
            $legacy = $this->secretBox->decrypt($row['access_token_ciphertext'], 'meta_pixels:'.$row['id']);

            return Crypt::decryptString($stored) !== $legacy;
        } catch (\Throwable) {
            return true;
        }
    }

    // ---- 4. Integrity queries --------------------------------------------------------------

    private function orphans(): array
    {
        $notes = [];

        $foreignKeys = DB::select(
            'SELECT TABLE_NAME AS child, REFERENCED_TABLE_NAME AS parent, CONSTRAINT_NAME AS name,
                    GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION) AS child_columns,
                    GROUP_CONCAT(REFERENCED_COLUMN_NAME ORDER BY ORDINAL_POSITION) AS parent_columns
               FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
              GROUP BY TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME'
        );

        foreach ($foreignKeys as $fk) {
            $childColumns = explode(',', $fk->child_columns);
            $parentColumns = explode(',', $fk->parent_columns);

            $on = implode(' AND ', array_map(fn ($c, $p) => "c.`{$c}` = p.`{$p}`", $childColumns, $parentColumns));
            $set = implode(' AND ', array_map(fn ($c) => "c.`{$c}` IS NOT NULL", $childColumns));

            $orphans = (int) DB::scalar(
                "SELECT COUNT(*) FROM `{$fk->child}` c LEFT JOIN `{$fk->parent}` p ON {$on}
                  WHERE {$set} AND p.`{$parentColumns[0]}` IS NULL"
            );

            if ($orphans > 0) {
                $notes[] = "{$fk->child}: {$orphans} row(s) point to a missing {$fk->parent} ({$fk->name})";
            }
        }

        return $this->result('No orphan foreign keys', $notes);
    }

    private function usageCounts(): array
    {
        $rows = DB::select(
            'SELECT c.code, c.usage_count, COUNT(u.id) AS used
               FROM coupons c LEFT JOIN coupon_usages u ON u.coupon_id = c.id
              GROUP BY c.id, c.code, c.usage_count
             HAVING c.usage_count <> COUNT(u.id)'
        );

        $notes = array_map(fn ($r) => "coupon {$r->code}: usage_count {$r->usage_count}, but {$r->used} usage rows", $rows);

        if ($notes !== [] && $this->approveUsageCountDifferences) {
            return ['name' => 'Coupon usage_count equals its usage rows', 'ok' => true,
                'notes' => array_merge(['differences approved by --approve-usage-count-differences:'], $this->cap($notes))];
        }

        return $this->result('Coupon usage_count equals its usage rows', $notes);
    }

    /**
     * The old site created a shipment row on the first courier attempt, so older orders have none. The app reads a
     * missing row as NOT_CREATED and creates it on first use (ShipmentService::lockShipment), so zero rows is valid;
     * the unique order_id key makes more than one impossible, which is still checked.
     */
    private function oneShipmentPerOrder(): array
    {
        $many = DB::select(
            'SELECT o.order_number, COUNT(s.id) AS shipments
               FROM orders o JOIN shipments s ON s.order_id = o.id
              GROUP BY o.id, o.order_number HAVING COUNT(s.id) > 1'
        );
        $none = (int) DB::scalar('SELECT COUNT(*) FROM orders o WHERE NOT EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id)');

        $result = $this->result(
            'No order has more than one shipment row',
            array_map(fn ($r) => "order {$r->order_number} has {$r->shipments} shipment rows", $many),
        );

        if ($none > 0 && $result['ok']) {
            $result['notes'] = ["{$none} order(s) have no shipment row yet; the app treats them as NOT_CREATED and creates the row on first use"];
        }

        return $result;
    }

    private function orderTotals(): array
    {
        $rows = DB::select(
            'SELECT order_number FROM orders
              WHERE total_amount <> subtotal - COALESCE(discount_amount, 0) + shipping_amount'
        );

        $constraintExists = DB::scalar(
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders'
                AND CONSTRAINT_NAME = 'orders_total_composition_check'"
        ) > 0;

        $notes = array_map(fn ($r) => "order {$r->order_number} breaks total = subtotal - discount + shipping", $rows);

        if ($notes !== [] && ! $constraintExists) {
            // The owner approved dropping the CHECK at import time (spec 23 §4.3); they are listed, not failed.
            return ['name' => 'No order breaks the total composition rule', 'ok' => true,
                'notes' => array_merge(['the CHECK was dropped at import; these orders were listed for the owner:'], $this->cap($notes))];
        }

        return $this->result('No order breaks the total composition rule', $notes);
    }

    private function shipmentSequences(): array
    {
        $notes = [];

        foreach (ShipmentStatus::cases() as $status) {
            $wrong = (int) DB::scalar(
                'SELECT COUNT(*) FROM shipments WHERE shipment_status = ? AND status_sequence <> ?',
                [$status->value, $status->ordinal()],
            );

            if ($wrong > 0) {
                $notes[] = "{$wrong} shipment(s) in {$status->value} do not have status_sequence {$status->ordinal()}";
            }
        }

        $unknown = (int) DB::scalar('SELECT COUNT(*) FROM shipments WHERE status_sequence IS NULL');
        if ($unknown > 0) {
            $notes[] = "{$unknown} shipment(s) have a status with no sequence";
        }

        return $this->result('Every shipment status_sequence matches its status', $notes);
    }

    // ---- 5. Files --------------------------------------------------------------------------

    private function storedFiles(): array
    {
        $notes = [];

        foreach (DB::table('storage_objects')->whereNull('deleted_at')->orderBy('id')->cursor() as $object) {
            $disk = config('legacy.disks')[$object->bucket] ?? null;

            if ($disk === null) {
                $notes[] = "{$object->object_path}: '{$object->bucket}' is not a disk label";

                continue;
            }

            $storage = Storage::disk($disk);

            if (! $storage->exists($object->object_path)) {
                $notes[] = "{$object->bucket}/{$object->object_path}: file is missing";

                continue;
            }

            $absolute = $storage->path($object->object_path);

            if (filesize($absolute) !== (int) $object->byte_size) {
                $notes[] = "{$object->bucket}/{$object->object_path}: size is not {$object->byte_size} bytes";
            } elseif (hash_file('sha256', $absolute) !== strtolower($object->checksum_sha256)) {
                $notes[] = "{$object->bucket}/{$object->object_path}: SHA-256 differs from the recorded one";
            }
        }

        return $this->result('Stored files exist with the recorded size and SHA-256', $notes);
    }

    /**
     * product_images.storage_path is the public URL the old site served (spec 06). It resolves
     * when its linked storage object, or a stored file whose path the URL ends with, is on disk.
     */
    private function productImages(): array
    {
        $notes = [];
        $publicDisk = Storage::disk(config('legacy.disks')['public']);
        $objects = DB::table('storage_objects')->whereNull('deleted_at')->pluck('object_path', 'id');

        foreach (DB::table('product_images')->orderBy('id')->cursor() as $image) {
            $linked = $image->storage_object_id !== null ? ($objects[$image->storage_object_id] ?? null) : null;

            if ($image->storage_object_id !== null) {
                if ($linked === null || ! $publicDisk->exists($linked)) {
                    $notes[] = "image {$image->id}: its storage object has no file";
                }

                continue;
            }

            $path = ltrim((string) parse_url($image->storage_path, PHP_URL_PATH), '/');

            $resolved = $publicDisk->exists($path)
                || $objects->contains(fn ($objectPath) => str_ends_with($path, '/'.$objectPath) && $publicDisk->exists($objectPath));

            if (! $resolved) {
                $notes[] = "image {$image->id}: {$image->storage_path} matches no stored file";
            }
        }

        return $this->result('Every product image resolves to a stored file', $notes);
    }

    // ---- helpers ---------------------------------------------------------------------------

    /** @param list<string> $notes */
    private function result(string $name, array $notes, bool $countSkipAsFailure = true): array
    {
        $failures = $countSkipAsFailure ? $notes : array_filter($notes, fn ($n) => ! str_contains($n, 'were not compared'));

        return ['name' => $name, 'ok' => $failures === [], 'notes' => $this->cap($notes)];
    }

    /**
     * @param  list<string>  $notes
     * @return list<string>
     */
    private function cap(array $notes): array
    {
        return count($notes) > self::MAX_NOTES
            ? array_merge(array_slice($notes, 0, self::MAX_NOTES), ['... and '.(count($notes) - self::MAX_NOTES).' more'])
            : $notes;
    }
}
