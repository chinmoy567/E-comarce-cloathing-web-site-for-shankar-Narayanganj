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

    /** An absolute URL for a stored path: a full URL is kept, a site path gets the canonical origin. */
    public static function absolute(string $urlOrPath): string
    {
        return str_starts_with($urlOrPath, 'http') ? $urlOrPath : self::to($urlOrPath);
    }

    public static function title(?string $title = null): string
    {
        $name = (string) config('site.name');
        $title = trim((string) $title);

        return $title === '' ? $name : $title.' | '.$name;
    }
}
