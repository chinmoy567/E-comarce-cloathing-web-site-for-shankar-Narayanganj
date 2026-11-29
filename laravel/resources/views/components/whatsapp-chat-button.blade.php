{{--
    Chat on WhatsApp (spec 19, 12-whatsapp-contact §12.3-§12.8). A plain anchor built by the server through
    App\Support\WhatsAppLink; it works with JavaScript off. $href is null when no valid number is configured,
    and then nothing renders (fail closed). No click handler, no tracking, no window.open, no floating widget.
    The Alpine variant selector only swaps the href attribute to the matching server-built link.
--}}
@props(['href' => null])

@if ($href)
    <a href="{{ $href }}" data-whatsapp target="_blank" rel="noopener noreferrer"
       {{ $attributes->class(['inline-flex min-h-12 w-full items-center justify-center rounded border-2 border-primary bg-background px-lg text-sm font-bold text-primary hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary md:w-auto md:flex-1']) }}>
        Chat on WhatsApp<span class="sr-only"> (opens in a new tab)</span>
    </a>
@endif
