<?php

use App\Support\SiteUrl;

if (! function_exists('site_url')) {
    /** Absolute URL on the canonical origin (APP_URL), e.g. site_url('products/x'). */
    function site_url(string $path = ''): string
    {
        return SiteUrl::to($path);
    }
}

if (! function_exists('absolute_url')) {
    function absolute_url(string $path = ''): string
    {
        return SiteUrl::to($path);
    }
}

if (! function_exists('page_title')) {
    /** "Title | Frabrilike", or just "Frabrilike" when no title is given. */
    function page_title(?string $title = null): string
    {
        return SiteUrl::title($title);
    }
}
