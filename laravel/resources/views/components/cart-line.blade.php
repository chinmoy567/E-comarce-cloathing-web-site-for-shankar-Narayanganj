{{-- One cart row. $line is a CartLine from CartPricingService::view(); prices are already server-computed. --}}
@props(['line'])

@php
    $quantity = $line['quantity'];
    $problem = match ($line['availability']) {
        'UNAVAILABLE' => 'This item is no longer available. Remove it to continue.',
        'OUT_OF_STOCK' => ($line['availableQuantity'] ?? 0) > 0
            ? 'Only '.$line['availableQuantity'].' left in stock. Lower the quantity or remove it to continue.'
            : 'This item is out of stock. Remove it to continue.',
        default => null,
    };
    $api = fn (string $name) => route('api.cart.items.'.$name, $line['variantId']);
    $form = fn (string $name) => route('cart.items.'.$name, $line['variantId']);
@endphp

<li data-line="{{ $line['variantId'] }}" class="p-lg">
    <div class="flex gap-md">
        <a href="{{ route('storefront.product', $line['productSlug']) }}" class="block size-20 shrink-0 overflow-hidden rounded border border-border" tabindex="-1" aria-hidden="true">
            <x-product-image :image="$line['image']" :alt="$line['productName']" sizes="80px" />
        </a>

        <div class="min-w-0 flex-1">
            <a href="{{ route('storefront.product', $line['productSlug']) }}" class="block truncate text-sm font-semibold text-text-primary hover:text-primary">{{ $line['productName'] }}</a>
            @if ($line['variantLabel'] !== '')
                <p class="mt-xs text-xs text-text-secondary">{{ $line['variantLabel'] }}</p>
            @endif
            <p class="mt-xs text-sm font-semibold text-primary">{{ format_bdt($line['unitPrice']) }}</p>

            <div class="mt-sm flex flex-wrap items-center gap-md">
                <div class="inline-flex items-center" role="group" aria-label="Quantity for {{ $line['productName'] }}">
                    <form method="POST" action="{{ $form('update') }}" data-api="{{ $api('update') }}" data-method="PATCH" data-quantity="{{ max($quantity - 1, 1) }}" x-on:submit.prevent="send">
                        @csrf @method('PATCH')
                        <input type="hidden" name="quantity" value="{{ max($quantity - 1, 1) }}">
                        <button type="submit" @disabled($quantity <= 1) aria-label="Decrease quantity"
                                class="inline-flex size-11 items-center justify-center rounded-l border border-border text-lg font-semibold text-text-primary hover:bg-surface disabled:opacity-40">&minus;</button>
                    </form>
                    <span class="inline-flex h-11 min-w-11 items-center justify-center border-y border-border px-sm text-sm font-semibold text-text-primary" aria-live="polite">{{ $quantity }}</span>
                    <form method="POST" action="{{ $form('update') }}" data-api="{{ $api('update') }}" data-method="PATCH" data-quantity="{{ min($quantity + 1, 99) }}" x-on:submit.prevent="send">
                        @csrf @method('PATCH')
                        <input type="hidden" name="quantity" value="{{ min($quantity + 1, 99) }}">
                        <button type="submit" @disabled($quantity >= 99) aria-label="Increase quantity"
                                class="inline-flex size-11 items-center justify-center rounded-r border border-border text-lg font-semibold text-text-primary hover:bg-surface disabled:opacity-40">+</button>
                    </form>
                </div>

                <form method="POST" action="{{ $form('remove') }}" data-api="{{ $api('remove') }}" data-method="DELETE" x-on:submit.prevent="send">
                    @csrf @method('DELETE')
                    <button type="submit" class="inline-flex min-h-11 items-center px-sm text-sm font-semibold text-text-secondary underline hover:text-primary">Remove</button>
                </form>
            </div>
        </div>

        <p class="shrink-0 text-sm font-bold text-text-primary">{{ format_bdt($line['lineTotal']) }}</p>
    </div>

    @if ($problem)
        <p role="alert" data-problem class="mt-sm rounded border border-error px-md py-sm text-xs text-error">{{ $problem }}</p>
    @endif
</li>
