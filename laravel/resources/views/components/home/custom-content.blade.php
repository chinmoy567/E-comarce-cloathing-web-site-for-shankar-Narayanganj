{{--
    CUSTOM_CONTENT (§13.3, §13.9). The body was sanitized on the server before it was stored (HtmlSanitizer), so it is
    the one place on the homepage printed with {!! !!}. Every other value is escaped with {{ }}.
--}}
@props(['section'])

@php($body = (string) ($section['contentConfig']['body'] ?? ''))

@if ($body !== '' || $section['title'])
    <section class="mx-auto w-full max-w-page px-lg" @if ($section['title']) aria-labelledby="custom-{{ $section['id'] }}" @endif data-section="custom-content">
        @if ($section['title'])
            <h2 id="custom-{{ $section['id'] }}" class="text-xl font-bold text-text-primary">{{ $section['title'] }}</h2>
        @endif
        @if ($body !== '')
            <div class="mt-md max-w-content space-y-md text-text-primary [&_a]:text-primary [&_a]:underline [&_h2]:text-lg [&_h2]:font-bold [&_h3]:font-bold [&_li]:ml-lg [&_ol]:list-decimal [&_ul]:list-disc">{!! $body !!}</div>
        @endif
    </section>
@endif
