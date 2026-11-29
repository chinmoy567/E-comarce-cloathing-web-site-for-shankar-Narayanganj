{{-- Stock state from the derived flag only (§5.1): the exact count is never published. --}}
@props(['outOfStock' => false])

<span {{ $attributes->class(['text-sm font-semibold', $outOfStock ? 'text-error' : 'text-accent']) }}>{{ $outOfStock ? 'Out of stock' : 'In stock' }}</span>
