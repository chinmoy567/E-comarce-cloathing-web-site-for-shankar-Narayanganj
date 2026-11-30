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

if (! function_exists('format_bdt')) {
    /** The one price format for every display: "৳ 1,500.00" (design skill; spec 07 assumption 7). */
    function format_bdt(string|int|float|null $amount): string
    {
        return '৳ '.number_format((float) $amount, 2, '.', ',');
    }
}

if (! function_exists('status_label')) {
    /** The customer-facing label of an order, payment or shipment status enum value (03-payment-order 3.6 to 3.8). */
    function status_label(BackedEnum|string|null $status): string
    {
        return \App\Support\StatusLabels::for($status);
    }
}

if (! function_exists('cms_link')) {
    /**
     * A CMS call-to-action link that is safe to put in an href, or null (defence in depth: the server already
     * rejects javascript:, data: and http: when the section is saved). Spec 17.
     */
    function cms_link(?string $url): ?string
    {
        if (! is_string($url) || $url === '' || preg_match('/[\x00-\x20\\\\]/', $url) === 1) {
            return null;
        }

        return (str_starts_with($url, '/') && ! str_starts_with($url, '//')) || str_starts_with($url, 'https://') ? $url : null;
    }
}
