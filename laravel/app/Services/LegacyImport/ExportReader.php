<?php

namespace App\Services\LegacyImport;

use Generator;
use JsonException;

/**
 * Reads the folder the export script wrote (spec 23 §5.2): manifest.json, one CSV per
 * table, and files/<legacy bucket>/<object path> for stored files. Read only.
 * A CSV `\N` (psql NULL) is returned as PHP null.
 */
final class ExportReader
{
    public function __construct(public readonly string $path)
    {
        if (! is_dir($path)) {
            throw new ImportException("Export folder not found: {$path}");
        }
    }

    /** @return array{tables: array<string, array{rows: int}>, money: array<string, string>} */
    public function manifest(): array
    {
        $file = $this->path.DIRECTORY_SEPARATOR.'manifest.json';

        if (! is_file($file)) {
            throw new ImportException('manifest.json is missing from the export folder.');
        }

        try {
            // Windows PowerShell 5.1 writes a UTF-8 BOM; json_decode rejects it.
            $json = preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($file));
            $manifest = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ImportException('manifest.json is not valid JSON.');
        }

        if (! is_array($manifest) || ! is_array($manifest['tables'] ?? null)) {
            throw new ImportException('manifest.json has no "tables" section.');
        }

        $manifest['money'] = is_array($manifest['money'] ?? null) ? $manifest['money'] : [];

        return $manifest;
    }

    /**
     * The tables to load, in import order. Every required table must be in the manifest and
     * have a CSV; an optional table is skipped when it is missing from the manifest.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        $tables = $this->manifest()['tables'];
        $unknown = array_diff(array_keys($tables), LegacyTables::ORDER);

        if ($unknown !== []) {
            throw new ImportException('The manifest lists tables this importer does not know: '.implode(', ', $unknown).'.');
        }

        $present = [];

        foreach (LegacyTables::ORDER as $table) {
            if (! isset($tables[$table])) {
                if (in_array($table, LegacyTables::OPTIONAL, true)) {
                    continue;
                }
                throw new ImportException("The manifest has no entry for the table {$table}.");
            }

            if (! is_int($tables[$table]['rows'] ?? null) || $tables[$table]['rows'] < 0) {
                throw new ImportException("The manifest row count for {$table} is not a number.");
            }

            if (! is_file($this->csvPath($table))) {
                throw new ImportException("{$table}.csv is missing from the export folder.");
            }

            $present[] = $table;
        }

        return $present;
    }

    public function csvPath(string $table): string
    {
        return $this->path.DIRECTORY_SEPARATOR.$table.'.csv';
    }

    /** @return list<string> */
    public function header(string $table): array
    {
        $handle = $this->open($table);
        $header = $this->readRow($handle);
        fclose($handle);

        if ($header === null) {
            throw new ImportException("{$table}.csv is empty (it needs at least a header row).");
        }

        return $this->cleanHeader($header);
    }

    /**
     * Rows as column => value, in file order. The key is the 1-based data row number.
     *
     * @return Generator<int, array<string, ?string>>
     */
    public function rows(string $table): Generator
    {
        $handle = $this->open($table);
        $header = $this->readRow($handle);

        if ($header === null) {
            fclose($handle);
            throw new ImportException("{$table}.csv is empty (it needs at least a header row).");
        }

        $header = $this->cleanHeader($header);
        $line = 0;

        try {
            while (($row = $this->readRow($handle)) !== null) {
                $line++;

                if (count($row) !== count($header)) {
                    throw new ImportException("{$table}.csv row {$line} has ".count($row).' fields, expected '.count($header).'.');
                }

                yield $line => array_combine($header, array_map(fn (?string $v) => $v === '\\N' ? null : $v, $row));
            }
        } finally {
            fclose($handle);
        }
    }

    public function filePath(string $legacyBucket, string $objectPath): string
    {
        return $this->path.DIRECTORY_SEPARATOR.'files'.DIRECTORY_SEPARATOR.$legacyBucket.DIRECTORY_SEPARATOR
            .str_replace('/', DIRECTORY_SEPARATOR, $objectPath);
    }

    /** @return resource */
    private function open(string $table)
    {
        $handle = fopen($this->csvPath($table), 'rb');

        if ($handle === false) {
            throw new ImportException("{$table}.csv could not be opened.");
        }

        return $handle;
    }

    /**
     * @param  resource  $handle
     * @return list<?string>|null
     */
    private function readRow($handle): ?array
    {
        do {
            $row = fgetcsv($handle, 0, ',', '"', '');
        } while ($row === [null]); // a blank line

        return $row === false ? null : $row;
    }

    /**
     * @param  list<?string>  $header
     * @return list<string>
     */
    private function cleanHeader(array $header): array
    {
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);

        return array_map(fn ($name) => trim((string) $name), $header);
    }
}
