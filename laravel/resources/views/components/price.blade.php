{{-- A price, and its struck-through compare-at price when there is a real discount. One format: format_bdt(). --}}
@props(['price', 'compareAt' => null, 'size' => 'md'])

<span {{ $attributes->class(['inline-flex flex-wrap items-baseline gap-x-sm']) }}>
    <span data-price class="{{ $size === 'lg' ? 'text-lg' : 'text-base' }} font-bold text-primary">{{ format_bdt($price) }}</span>
    @if ($compareAt)
        <span data-compare-at class="text-sm text-text-secondary line-through">{{ format_bdt($compareAt) }}</span>
    @endif
</span>
