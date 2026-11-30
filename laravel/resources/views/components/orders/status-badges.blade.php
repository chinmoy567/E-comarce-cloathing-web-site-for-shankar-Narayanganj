{{-- Order, payment and shipment status as THREE separate badges (07-order-state-machine 5.21.11): never merged, never
     derived from each other. Customer styling, deliberately not the admin badges. Labels come from the one map. --}}
@props(['orderStatus', 'paymentStatus', 'shipmentStatus'])
@php
    $tone = function ($status): string {
        return match ($status->value) {
            'DELIVERED', 'PAID_VERIFIED', 'PAID_COLLECTED', 'CONFIRMED' => 'border-accent text-accent',
            'CANCELLED', 'REJECTED', 'RETURNED', 'DELIVERY_FAILED', 'CREATION_FAILED' => 'border-error text-error',
            default => 'border-border text-text-primary',
        };
    };
    $rows = [['Order', $orderStatus], ['Payment', $paymentStatus], ['Shipment', $shipmentStatus]];
@endphp
<dl {{ $attributes->class('flex flex-wrap gap-sm text-xs') }} data-status-badges>
    @foreach ($rows as [$name, $status])
        <div class="inline-flex items-center gap-xs">
            <dt class="text-text-secondary">{{ $name }}:</dt>
            <dd class="rounded border px-sm py-xs font-semibold {{ $tone($status) }}" data-status="{{ strtolower($name) }}">{{ status_label($status) }}</dd>
        </div>
    @endforeach
</dl>
