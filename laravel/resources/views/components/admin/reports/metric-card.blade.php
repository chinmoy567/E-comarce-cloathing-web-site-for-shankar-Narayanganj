{{-- One figure. The value is formatted by the caller from what the server returned; the page never computes it. --}}
@props(['label', 'value', 'hint' => null, 'attention' => false, 'href' => null])
<div {{ $attributes->class(['w-[60%] shrink-0 snap-start rounded border bg-white p-lg md:w-auto', $attention ? 'border-2 border-warning' : 'border-border']) }} data-testid="metric">
    <p class="text-xs text-text-secondary">{{ $label }}</p>
    <p class="mt-xs text-xl font-bold text-text-primary md:text-2xl" data-metric-value>
        @if ($href)
            <a href="{{ $href }}" class="inline-flex min-h-11 items-center text-primary hover:underline">{{ $value }}</a>
        @else
            {{ $value }}
        @endif
    </p>
    @if ($hint)
        <p class="mt-xs text-xs text-text-secondary">{{ $hint }}</p>
    @endif
</div>
