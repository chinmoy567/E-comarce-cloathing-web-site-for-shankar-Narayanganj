<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A CMS call-to-action link (13-homepage-cms §13.13): either a relative storefront
 * path ("/products/shirts") or an https URL on the site's own domain or a configured
 * allowed host. Never javascript:, data:, protocol-relative or http: links.
 */
final class StorefrontOrHttpsUrl implements ValidationRule
{
    public static function passes(mixed $value): bool
    {
        if (! is_string($value) || $value === '' || preg_match('/[\x00-\x20\\\\]/', $value) === 1) {
            return false;
        }

        // Relative path: one leading slash (not "//host"), no scheme.
        if (str_starts_with($value, '/')) {
            return ! str_starts_with($value, '//');
        }

        $parts = parse_url($value);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $allowed = array_merge([(string) parse_url((string) config('site.url'), PHP_URL_HOST)], (array) config('site.cta_hosts', []));

        return in_array(strtolower($parts['host']), array_map('strtolower', array_filter($allowed)), true);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::passes($value)) {
            $fail('The link must be a path on this site or an https link to an allowed website.');
        }
    }
}
