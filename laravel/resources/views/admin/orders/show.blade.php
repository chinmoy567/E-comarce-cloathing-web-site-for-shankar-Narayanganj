@extends('layouts.admin')

@section('title', 'Order '.$order->order_number)

@section('content')
    @php
        $tz = config('site.timezone', 'Asia/Dhaka');
        $when = fn ($t) => $t->setTimezone($tz)->format('j M Y, g:i a');
        $can = fn (string $action) => in_array($action, $allowedActions, true);
        $isBkash = $order->payment_method->value === 'BKASH';
        $customer = $order->customer;
        $label = fn (string $v) => ucfirst(strtolower(str_replace('_', ' ', $v)));
        $bar = $allowedActions !== [];
    @endphp

    @if ($errors->any())
        <ul role="alert" class="mb-lg list-disc rounded border-2 border-error bg-white py-md pl-2xl pr-lg text-sm text-error">
            @foreach ($errors->all() as $message) <li>{{ $message }}</li> @endforeach
        </ul>
    @endif

    <p><a href="{{ route('admin.orders.index') }}" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline">&larr; All orders</a></p>

    <div class="mt-sm flex flex-wrap items-center justify-between gap-md">
        <h1 class="font-mono text-2xl font-bold text-text-primary" data-testid="order-number">{{ $order->order_number }}</h1>
        <p class="text-sm text-text-secondary">Placed {{ $when($order->created_at) }}</p>
    </div>

    {{-- Three separate statuses (05-admin-operations 5.2, 07-order-state-machine 5.21.11). --}}
    <section class="mt-lg rounded border border-border bg-white p-lg" aria-label="Statuses">
        <dl class="grid gap-md sm:grid-cols-3">
            <div><dt class="text-xs text-text-secondary">Order</dt><dd class="mt-xs">@include('admin.orders._status-badge', ['kind' => 'order', 'value' => $order->order_status->value])</dd></div>
            <div><dt class="text-xs text-text-secondary">Payment</dt><dd class="mt-xs">@include('admin.orders._status-badge', ['kind' => 'payment', 'value' => $order->payment_status->value])</dd></div>
            <div><dt class="text-xs text-text-secondary">Shipment</dt><dd class="mt-xs">@include('admin.orders._status-badge', ['kind' => 'shipment', 'value' => $shipmentStatus->value])</dd></div>
        </dl>
        <p class="mt-md text-sm text-text-secondary">Paid by {{ $isBkash ? 'bKash' : 'cash on delivery' }}.</p>
    </section>

    @if ($hasDiscrepancy)
        <section class="mt-lg rounded border-2 border-error bg-white p-lg" aria-label="Cash not collected" data-testid="cod-discrepancy">
            <h2 class="font-semibold text-error">Delivered, but the cash is not collected</h2>
            <p class="mt-xs text-sm text-text-primary">The courier marked this order delivered, but the {{ format_bdt($order->total_amount) }} is still pending collection. Resolve it by hand.</p>
            @if ($can('cod_collected'))
                <div class="mt-md flex flex-wrap items-start gap-md">
                    <form method="POST" action="{{ route('admin.orders.payment.collection', $order->order_number) }}">
                        @csrf
                        <input type="hidden" name="outcome" value="COLLECTED">
                        <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">Mark collected</button>
                    </form>
                    <details class="rounded border border-border p-md">
                        <summary class="inline-flex min-h-11 cursor-pointer items-center text-sm font-semibold text-error">Mark not recoverable</summary>
                        <form method="POST" action="{{ route('admin.orders.payment.collection', $order->order_number) }}" class="mt-md space-y-sm">
                            @csrf
                            <input type="hidden" name="outcome" value="NOT_RECOVERABLE">
                            <label for="nr-reason" class="block text-sm font-medium">Reason (required)</label>
                            <textarea id="nr-reason" name="reason" rows="2" maxlength="500" required class="block w-full rounded border border-border px-md py-sm"></textarea>
                            <button type="submit" class="inline-flex min-h-11 items-center rounded bg-error px-lg font-semibold text-white">Confirm not recoverable</button>
                        </form>
                    </details>
                </div>
            @endif
        </section>
    @endif

    <div class="mt-lg grid gap-lg lg:grid-cols-2">
        <section class="rounded border border-border bg-surface p-lg" aria-labelledby="customer-heading">
            <h2 id="customer-heading" class="font-semibold text-text-primary">Customer</h2>
            <p class="mt-sm text-text-primary">
                {{ $order->full_name }}
                <span class="ml-xs rounded border border-border px-sm py-xs text-xs font-semibold text-text-secondary" data-badge="account">{{ $isGuest ? 'Guest' : 'Registered' }}</span>
            </p>
            <p class="mt-xs text-sm"><a href="tel:{{ $order->phone_number }}" class="inline-flex min-h-11 items-center text-primary hover:underline">{{ $order->phone_number }}</a></p>
            @if ($customer?->email)
                <p class="text-sm"><a href="mailto:{{ $customer->email }}" class="inline-flex min-h-11 items-center text-primary hover:underline">{{ $customer->email }}</a></p>
            @endif
            @can('customer.view')
                @if ($customer) <p class="text-sm"><a href="{{ route('admin.customers.show', $customer->id) }}" class="inline-flex min-h-11 items-center text-primary hover:underline">Customer record and order history</a></p> @endif
            @endcan
            <h3 class="mt-md text-sm font-semibold text-text-primary">Delivery address</h3>
            <address class="mt-xs text-sm not-italic text-text-primary">
                {{ $order->detailed_address }}<br>
                {{ $label($order->ward_unit_type?->value ?? '') }}: {{ $order->ward_unit_name }}<br>
                {{ $label($order->area_unit_type?->value ?? '') }}: {{ $order->area_unit_name }}<br>
                {{ $order->district }}, {{ $order->division }}@if ($order->postal_code) {{ $order->postal_code }}@endif
            </address>
            @if ($order->delivery_instructions)
                <p class="mt-sm text-sm text-text-secondary">Delivery instructions: {{ $order->delivery_instructions }}</p>
            @endif
        </section>

        <section class="rounded border border-border bg-white p-lg" aria-labelledby="items-heading">
            <h2 id="items-heading" class="font-semibold text-text-primary">Items</h2>
            <ul class="mt-sm divide-y divide-border">
                @foreach ($order->items as $item)
                    <li class="flex flex-wrap items-baseline justify-between gap-sm py-md" data-testid="order-item">
                        <span class="text-sm text-text-primary">{{ $item->product_name }}@if ($item->variant_description) <span class="text-text-secondary">({{ $item->variant_description }})</span>@endif<span class="block text-xs text-text-secondary">{{ $item->quantity }} &times; {{ format_bdt($item->unit_price) }}</span></span>
                        <span class="text-sm font-semibold text-text-primary">{{ format_bdt($item->line_total) }}</span>
                    </li>
                @endforeach
            </ul>
            <dl class="mt-md space-y-xs text-sm">
                <div class="flex justify-between"><dt class="text-text-secondary">Subtotal</dt><dd>{{ format_bdt($order->subtotal) }}</dd></div>
                @if ($order->coupon_code)
                    <div class="flex justify-between" data-testid="coupon-line"><dt class="text-text-secondary">Coupon {{ $order->coupon_code }}</dt><dd>&minus; {{ format_bdt($order->discount_amount ?? 0) }}</dd></div>
                @endif
                <div class="flex justify-between"><dt class="text-text-secondary">Shipping</dt><dd>{{ format_bdt($order->shipping_amount) }}</dd></div>
                <div class="flex justify-between border-t border-border pt-sm text-base font-bold"><dt>Total</dt><dd class="text-primary">{{ format_bdt($order->total_amount) }}</dd></div>
            </dl>
        </section>
    </div>

    @if ($canViewPayment)
        <section class="mt-lg rounded border border-border bg-white p-lg" aria-labelledby="payment-heading" data-testid="payment-panel">
            <h2 id="payment-heading" class="font-semibold text-text-primary">Payment</h2>
            <dl class="mt-sm grid gap-sm text-sm sm:grid-cols-3">
                <div><dt class="text-text-secondary">Method</dt><dd>{{ $isBkash ? 'bKash' : 'Cash on delivery' }}</dd></div>
                <div><dt class="text-text-secondary">Amount due</dt><dd class="font-semibold">{{ format_bdt($order->total_amount) }}</dd></div>
                <div><dt class="text-text-secondary">Status</dt><dd>@include('admin.orders._status-badge', ['kind' => 'payment', 'value' => $order->payment_status->value])</dd></div>
                @if ($isBkash)
                    <div><dt class="text-text-secondary">Transaction ID</dt><dd class="font-mono" data-testid="txn-id">{{ $order->bkash_transaction_id ?? 'Not submitted yet' }}</dd></div>
                    <div><dt class="text-text-secondary">Screenshot</dt>
                        <dd>@if ($order->payment_proof_object_id)
                            <a href="{{ route('admin.orders.payment.proof', $order->order_number) }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center text-primary hover:underline">Open screenshot</a>
                        @else None @endif</dd>
                    </div>
                @endif
            </dl>

            @if ($canReviewPayment && $paymentEvents !== [])
                <h3 class="mt-md text-sm font-semibold text-text-primary">Submissions and decisions</h3>
                <ol class="mt-sm space-y-sm text-sm">
                    @foreach ($paymentEvents as $event)
                        <li class="rounded border border-border p-md" data-event="{{ $event['kind'] }}">
                            <span class="font-semibold">{{ ['submitted' => 'Customer submitted details', 'rejected' => 'Rejected', 'verified' => 'Verified'][$event['kind']] }}</span>
                            <span class="text-text-secondary">{{ $when($event['at']) }}</span>
                            @if ($event['transactionId']) <span class="block text-text-secondary">Replaced Transaction ID: <span class="font-mono">{{ $event['transactionId'] }}</span></span> @endif
                            @if ($event['kind'] === 'submitted' && $event['hasProof']) <span class="block text-text-secondary">Included a screenshot.</span> @endif
                            @if ($event['reason']) <span class="block text-text-primary">Reason: {{ $event['reason'] }}</span> @endif
                            @if ($event['by']) <span class="block text-text-secondary">By {{ $event['by'] }}</span> @endif
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>
    @endif

    {{-- Slots filled by later steps: the customer risk check (spec 16) and the courier shipment (spec 14). --}}
    <section class="mt-lg rounded border border-border bg-white p-lg" aria-labelledby="risk-heading" data-slot="customer-risk">
        <h2 id="risk-heading" class="font-semibold text-text-primary">Customer risk</h2>
        <p class="mt-xs text-sm text-text-secondary">Not checked yet.</p>
    </section>

    <section class="mt-lg rounded border border-border bg-white p-lg" aria-labelledby="shipment-heading" data-slot="shipment">
        <h2 id="shipment-heading" class="font-semibold text-text-primary">Shipment</h2>
        @if ($order->shipment && $order->shipment->courier)
            <dl class="mt-sm grid gap-sm text-sm sm:grid-cols-3">
                <div><dt class="text-text-secondary">Courier</dt><dd>{{ $order->shipment->courier }}</dd></div>
                <div><dt class="text-text-secondary">Consignment</dt><dd class="font-mono">{{ $order->shipment->courier_order_id ?? '—' }}</dd></div>
                <div><dt class="text-text-secondary">Status</dt><dd>@include('admin.orders._status-badge', ['kind' => 'shipment', 'value' => $shipmentStatus->value])</dd></div>
            </dl>
            @if ($order->shipment->courier_error) <p class="mt-sm text-sm text-error">Last courier error: {{ $order->shipment->courier_error }}</p> @endif
        @else
            <p class="mt-xs text-sm text-text-secondary">No shipment yet. Creating one comes with the courier step.</p>
        @endif
    </section>

    @can('order.update')
        <section class="mt-lg rounded border border-border bg-white p-lg" aria-labelledby="edit-heading">
            <h2 id="edit-heading" class="font-semibold text-text-primary">Notes and delivery details</h2>
            <form method="POST" action="{{ route('admin.orders.update', $order->order_number) }}" class="mt-sm space-y-md">
                @csrf @method('PATCH')
                <div>
                    <label for="internal_note" class="block text-sm font-medium">Internal note (staff only)</label>
                    <textarea id="internal_note" name="internal_note" rows="2" maxlength="2000" class="mt-xs block w-full rounded border border-border px-md py-sm">{{ old('internal_note', $order->internal_note) }}</textarea>
                </div>
                @if ($editable)
                    <div>
                        <label for="delivery_instructions" class="block text-sm font-medium">Delivery instructions (max 250)</label>
                        <textarea id="delivery_instructions" name="delivery_instructions" rows="2" maxlength="250" class="mt-xs block w-full rounded border border-border px-md py-sm">{{ old('delivery_instructions', $order->delivery_instructions) }}</textarea>
                    </div>
                @else
                    <p class="text-sm text-text-secondary">Contact, address and delivery instructions are locked because a shipment exists.</p>
                @endif
                <button type="submit" class="inline-flex min-h-11 items-center rounded border border-primary px-lg font-semibold text-primary hover:bg-surface">Save</button>
            </form>
        </section>
    @endcan

    <section class="mt-lg rounded border border-border bg-white p-lg" aria-labelledby="history-heading">
        <h2 id="history-heading" class="font-semibold text-text-primary">History</h2>
        @if ($history === [])
            <p class="mt-xs text-sm text-text-secondary">No status changes yet.</p>
        @else
            <ol class="mt-sm space-y-sm border-l-2 border-border pl-lg" data-testid="history">
                @foreach ($history as $row)
                    <li class="text-sm">
                        <span class="font-semibold text-text-primary">{{ $label($row->status_field->value) }}: {{ $label($row->previous_status ?? 'none') }} &rarr; {{ $label($row->new_status) }}</span>
                        <span class="block text-xs text-text-secondary">{{ $when($row->created_at) }} &middot; {{ $row->actor?->user_identifier ?? ($row->actor_type->value === 'SYSTEM' ? 'System' : 'Customer') }}</span>
                        @if ($row->reason) <span class="block text-text-primary">Reason: {{ $row->reason }}</span> @endif
                    </li>
                @endforeach
            </ol>
        @endif
    </section>

    {{-- Only what the actor may do right now. The buttons are a convenience: every route re-checks on the server. --}}
    @if ($bar)
        <div class="sticky bottom-0 z-10 -mx-lg mt-2xl border-t border-border bg-white px-lg py-md shadow-sm" data-testid="action-bar">
            <div class="mx-auto flex max-w-page flex-wrap items-start gap-md">
                @if ($can('verify_payment'))
                    <form method="POST" action="{{ route('admin.orders.payment.verify', $order->order_number) }}">@csrf
                        <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">Verify payment</button>
                    </form>
                @endif
                @if ($can('confirm'))
                    <form method="POST" action="{{ route('admin.orders.confirm', $order->order_number) }}">@csrf
                        <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">Confirm order</button>
                    </form>
                @endif
                @if ($can('cod_confirm'))
                    <form method="POST" action="{{ route('admin.orders.cod-confirm', $order->order_number) }}">@csrf
                        <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">Confirm COD order</button>
                    </form>
                @endif
                @if ($can('processing'))
                    <form method="POST" action="{{ route('admin.orders.processing', $order->order_number) }}">@csrf
                        <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">Start processing</button>
                    </form>
                @endif
                @if ($can('reject_payment'))
                    <details class="rounded border border-border p-md">
                        <summary class="inline-flex min-h-11 cursor-pointer items-center text-sm font-semibold text-error">Reject payment</summary>
                        <form method="POST" action="{{ route('admin.orders.payment.reject', $order->order_number) }}" class="mt-md w-72 max-w-full space-y-sm">
                            @csrf
                            <label for="rej-code" class="block text-sm font-medium">Reason</label>
                            <select id="rej-code" name="reasonCode" class="block min-h-11 w-full rounded border border-border bg-white px-md">
                                @foreach ($rejectionReasons as $code => $text) <option value="{{ $code }}">{{ $text }}</option> @endforeach
                            </select>
                            <label for="rej-text" class="block text-sm font-medium">Details (required)</label>
                            <textarea id="rej-text" name="reason" rows="2" maxlength="500" required class="block w-full rounded border border-border px-md py-sm"></textarea>
                            <p class="text-xs text-text-secondary">Call {{ $order->phone_number }} so the customer can resubmit.</p>
                            <button type="submit" class="inline-flex min-h-11 items-center rounded bg-error px-lg font-semibold text-white">Reject payment</button>
                        </form>
                    </details>
                @endif
                @if ($can('cancel'))
                    <details class="rounded border border-border p-md">
                        <summary class="inline-flex min-h-11 cursor-pointer items-center text-sm font-semibold text-error">Cancel order</summary>
                        <form method="POST" action="{{ route('admin.orders.cancel', $order->order_number) }}" class="mt-md w-72 max-w-full space-y-sm">
                            @csrf
                            <label for="cancel-reason" class="block text-sm font-medium">Reason (required)</label>
                            <textarea id="cancel-reason" name="reason" rows="2" maxlength="500" required class="block w-full rounded border border-border px-md py-sm"></textarea>
                            <button type="submit" class="inline-flex min-h-11 items-center rounded bg-error px-lg font-semibold text-white">Cancel order</button>
                        </form>
                    </details>
                @endif
            </div>
        </div>
    @endif
@endsection
