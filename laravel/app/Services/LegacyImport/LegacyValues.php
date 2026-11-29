<?php

namespace App\Services\LegacyImport;

/**
 * The mechanical conversions of spec 23 §5.3, and the normal form legacy:verify compares in
 * (§5.4 step 3: booleans, decimals and timestamps are normalised before comparing).
 */
final class LegacyValues
{
    /** Node's bcrypt writes $2b$ (or $2a$); PHP's bcrypt driver expects $2y$. Same algorithm, same hash. */
    public static function passwordHash(?string $hash): ?string
    {
        if ($hash === null) {
            return null;
        }

        // A callback, not a replacement string: '$2y$' would be read as a back-reference.
        return preg_replace_callback('/^\$2[ab]\$/', fn () => '$2y$', $hash);
    }

    /** psql writes booleans as t/f unless the export asked for 1/0 (§5.2 step 2). */
    public static function boolean(string $value): string
    {
        return match (strtolower($value)) {
            '1', 't', 'true' => '1',
            '0', 'f', 'false' => '0',
            default => throw new ImportException("'{$value}' is not a boolean."),
        };
    }

    /** storage_objects.bucket becomes the disk label chosen by the row's visibility. */
    public static function bucketLabel(?string $visibility): string
    {
        $label = config('legacy.bucket_labels')[strtoupper((string) $visibility)] ?? null;

        if ($label === null) {
            throw new ImportException("A storage object has the visibility '{$visibility}', which has no disk label.");
        }

        return $label;
    }

    /**
     * One column in the form both sides are compared in.
     *
     * @param  array{type: string, scale: int}  $column
     */
    public static function canonical(array $column, ?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        switch ($column['type']) {
            case 'tinyint':
                return self::boolean($value);
            case 'smallint':
            case 'int':
            case 'mediumint':
            case 'bigint':
                return (string) (int) $value;
            case 'decimal':
                return bcadd($value, '0', $column['scale']);
            case 'datetime':
            case 'timestamp':
                return self::timestamp($value);
            case 'json':
                $decoded = json_decode($value, true);

                return json_last_error() === JSON_ERROR_NONE ? json_encode(self::sortKeys($decoded)) : $value;
            default:
                return $value;
        }
    }

    /** 'YYYY-MM-DD HH:MM:SS' with exactly six fraction digits (PostgreSQL writes .US, MySQL datetime(6)). */
    public static function timestamp(string $value): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?/', $value, $m)) {
            return $m[1].' '.$m[2].'.'.str_pad($m[3] ?? '', 6, '0');
        }

        return $value;
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::sortKeys(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
