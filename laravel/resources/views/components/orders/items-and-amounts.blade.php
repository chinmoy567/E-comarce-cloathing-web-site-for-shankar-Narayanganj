{{-- The item list and money block shared by the guest result and the account detail, so the two cannot diverge. --}}
@props(['items', 'amounts', 'appliedCouponCode' => null])
<div {{ $attributes }}>
    <ul class="divide-y divide-border">
        @foreach ($items as $item)
            <li class="flex justify-between gap-md py-sm text-sm">
                <span class="min-w-0">
                    <span class="block font-semibold text-text-primary">{{ $item['productName'] }}</span>
                    @if ($item['variantLabel'])<span class="block text-xs text-text-secondary">{{ $item['variantLabel'] }}</span>@endif
                    <span class="block text-xs text-text-secondary">Qty {{ $item['quantity'] }} &times; {{ format_bdt($item['unitPrice']) }}</span>
                </span>
                <span class="shrink-0 font-semibold">{{ format_bdt($item['lineTotal']) }}</span>
            </li>
        @endforeach
    </ul>
    <dl class="mt-md space-y-sm border-t border-border pt-md text-sm">
        <div class="flex justify-between"><dt class="text-text-secondary">Subtotal</dt><dd>{{ format_bdt($amounts['subtotal']) }}</dd></div>
        @if ($appliedCouponCode)
            <div class="flex justify-between"><dt class="text-text-secondary">Discount ({{ $appliedCouponCode }})</dt><dd class="text-accent">&minus; {{ format_bdt($amounts['discountAmount']) }}</dd></div>
        @endif
        <div class="flex justify-between"><dt class="text-text-secondary">Delivery</dt><dd>{{ format_bdt($amounts['shippingAmount']) }}</dd></div>
        <div class="flex justify-between border-t border-border pt-sm text-base"><dt class="font-bold">Total</dt><dd class="font-bold">{{ format_bdt($amounts['totalAmount']) }}</dd></div>
    </dl>
</div>
