{{-- One status badge. The three statuses are always shown as three badges, never merged (05-admin-operations 5.2). --}}
@php
    $tone = match ($value) {
        'CONFIRMED', 'PROCESSING', 'PAID_VERIFIED', 'PAID_COLLECTED', 'DELIVERED', 'CREATED', 'SHIPPED', 'IN_TRANSIT', 'OUT_FOR_DELIVERY' => 'border-success text-text-primary',
        'CANCELLED', 'REJECTED', 'CREATION_FAILED', 'DELIVERY_FAILED', 'RETURNED' => 'border-error text-error',
        'PENDING_CONFIRMATION', 'COD_VERIFICATION_PENDING', 'PENDING_VERIFICATION', 'PENDING_COLLECTION', 'CREATING' => 'border-primary text-primary',
        default => 'border-border text-text-secondary',
    };
@endphp
<span class="inline-block whitespace-nowrap rounded border px-sm py-xs text-xs font-semibold {{ $tone }}" data-status-kind="{{ $kind }}" data-status="{{ $value }}">{{ ucfirst(strtolower(str_replace('_', ' ', $value))) }}</span>
