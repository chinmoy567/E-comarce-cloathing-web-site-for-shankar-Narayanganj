<?php

namespace App\Support;

/** Canonical URLs and page titles built from config/site.php (01-overview.md §1.0). */
final class SiteUrl
{
    public static function to(string $path = ''): string
    {
        $base = rtrim((string) config('site.url'), '/');
        $path = ltrim($path, '/');

        return $path === '' ? $base : $base.'/'.$path;
    }

    public static function title(?string $title = null): string
    {
        $name = (string) config('site.name');
        $title = trim((string) $title);

        return $title === '' ? $name : $title.' | '.$name;
    }
}
