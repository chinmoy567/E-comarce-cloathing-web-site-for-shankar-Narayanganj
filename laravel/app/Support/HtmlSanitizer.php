<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer as SymfonySanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Server-side rich-text sanitizer (11-security-hardening §11.6, spec 04). Rich text is
 * cleaned BEFORE it is stored (product descriptions, CMS copy); Blade still escapes
 * everything else with {{ }} and prints only sanitized HTML with {!! !!}.
 *
 * Strict allowlist: no script, style, iframe, forms or event handlers; links are
 * https/http/mailto only; relative links stay relative.
 */
final class HtmlSanitizer
{
    private static ?SymfonySanitizer $instance = null;

    public static function clean(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        return self::instance()->sanitize($html);
    }

    private static function instance(): SymfonySanitizer
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $config = (new HtmlSanitizerConfig)
            ->allowElement('p')->allowElement('br')->allowElement('strong')->allowElement('b')
            ->allowElement('em')->allowElement('i')->allowElement('u')
            ->allowElement('ul')->allowElement('ol')->allowElement('li')
            ->allowElement('h2')->allowElement('h3')->allowElement('h4')
            ->allowElement('blockquote')->allowElement('hr')
            ->allowElement('a', ['href', 'title'])
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->allowRelativeLinks()
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
            ->withMaxInputLength(100000);

        return self::$instance = new SymfonySanitizer($config);
    }
}
