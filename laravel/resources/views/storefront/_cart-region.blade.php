{{-- The part of /cart that changes: the lines and the summary. Rendered on load and re-fetched after each change. --}}
@if (count($cart['lines']) === 0)
    <div class="mt-2xl rounded border border-border bg-white p-2xl text-center">
        <p class="text-base font-semibold text-text-primary">Your cart is empty</p>
        <p class="mt-sm text-sm text-text-secondary">Browse the shop and add something you like.</p>
        <a href="{{ route('storefront.products') }}" class="mt-lg inline-flex min-h-11 items-center justify-center rounded bg-primary px-2xl font-semibold text-white hover:bg-primary-hover">Continue Shopping</a>
    </div>
@else
    <ul class="mt-md divide-y divide-border border-y border-border bg-white" aria-label="Items in your cart">
        @foreach ($cart['lines'] as $line)
            <x-cart-line :line="$line" />
        @endforeach
    </ul>

    <x-cart-summary :cart="$cart" />
@endif
