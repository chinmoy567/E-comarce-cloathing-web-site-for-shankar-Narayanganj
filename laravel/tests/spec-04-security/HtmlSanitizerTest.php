<?php

use App\Support\HtmlSanitizer;

// Spec 04 acceptance 12, test 10 (11-security-hardening §11.6).
it('strips script tags and event handlers (acceptance 12)', function () {
    expect(HtmlSanitizer::clean('<p onclick="x()">hi</p><script>y()</script>'))->toBe('<p>hi</p>');
});

it('removes javascript: and data: links but keeps https and relative links', function () {
    expect(HtmlSanitizer::clean('<a href="javascript:alert(1)">x</a>'))->not->toContain('javascript')
        ->and(HtmlSanitizer::clean('<a href="data:text/html;base64,AAA">x</a>'))->not->toContain('data:')
        ->and(HtmlSanitizer::clean('<a href="https://frabrilike.com/a">x</a>'))->toContain('href="https://frabrilike.com/a"')
        ->and(HtmlSanitizer::clean('<a href="/sale">x</a>'))->toContain('href="/sale"');
});

it('forces rel on links and drops target', function () {
    expect(HtmlSanitizer::clean('<a href="https://example.com" target="_blank">x</a>'))
        ->toContain('rel="noopener noreferrer nofollow"')->not->toContain('target=');
});

it('drops style, iframe, form, img onerror and inline styles', function () {
    $dirty = '<style>*{}</style><iframe src="https://evil"></iframe><form action="/x"><input></form><img src=x onerror=alert(1)><p style="x:y">ok</p>';

    expect(HtmlSanitizer::clean($dirty))->toBe('<p>ok</p>');
});

it('keeps the formatting an editor needs', function () {
    $html = '<h2>Title</h2><p><strong>bold</strong> <em>it</em></p><ul><li>one</li></ul>';

    expect(HtmlSanitizer::clean($html))->toBe($html);
});

it('returns an empty string for null or blank input', function () {
    expect(HtmlSanitizer::clean(null))->toBe('')->and(HtmlSanitizer::clean('  '))->toBe('');
});
