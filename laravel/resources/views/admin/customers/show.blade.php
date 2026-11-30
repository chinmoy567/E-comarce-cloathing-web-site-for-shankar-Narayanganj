@extends('layouts.admin')

@section('title', $customer->full_name)

@section('content')
    @php
        $tz = config('site.timezone', 'Asia/Dhaka');
        $day = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->setTimezone($tz)->format('j M Y') : '—';
    @endphp

    @if ($errors->any())
        <ul role="alert" class="mb-lg list-disc rounded border-2 border-error bg-white py-md pl-2xl pr-lg text-sm text-error">
            @foreach ($errors->all() as $message) <li>{{ $message }}</li> @endforeach
        </ul>
    @endif

    <p><a href="{{ route('admin.customers.index') }}" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline">&larr; All customers</a></p>

    <div class="mt-sm flex flex-wrap items-center gap-md">
        <h1 class="text-2xl font-bold text-text-primary">{{ $customer->full_name }}</h1>
        <span class="rounded border border-border px-sm py-xs text-xs font-semibold text-text-secondary" data-badge="account">{{ $isRegistered ? 'Registered' : 'Guest' }}</span>
        @if ($isRegistered && $accountActive === false) <span class="rounded border border-error px-sm py-xs text-xs font-semibold text-error">Account disabled</span> @endif
    </div>

    <div class="mt-lg grid gap-lg lg:grid-cols-2">
        <section class="rounded border border-border bg-white p-lg" aria-labelledby="contact-heading">
            <h2 id="contact-heading" class="font-semibold text-text-primary">Contact and address</h2>
            <p class="mt-sm text-sm"><a href="tel:{{ $customer->phone_number }}" class="inline-flex min-h-11 items-center text-primary hover:underline">{{ $customer->phone_number }}</a></p>
            @if ($customer->email) <p class="text-sm"><a href="mailto:{{ $customer->email }}" class="inline-flex min-h-11 items-center text-primary hover:underline">{{ $customer->email }}</a></p> @endif
            <address class="mt-sm text-sm not-italic text-text-primary">
                {{ $customer->detailed_address }}<br>
                {{ ucfirst(strtolower($customer->ward_unit_type->value)) }}: {{ $customer->ward_unit_name }}<br>
                {{ ucfirst(strtolower($customer->area_unit_type->value)) }}: {{ $customer->area_unit_name }}<br>
                {{ $customer->district }}, {{ $customer->division }}@if ($customer->postal_code) {{ $customer->postal_code }}@endif
            </address>
        </section>

        <section class="rounded border border-border bg-white p-lg" aria-labelledby="orders-heading">
            <h2 id="orders-heading" class="font-semibold text-text-primary">Orders</h2>
            <dl class="mt-sm grid grid-cols-2 gap-sm text-sm">
                <div><dt class="text-text-secondary">Total</dt><dd class="font-semibold" data-testid="stat-orders">{{ $stats['orders'] }}</dd></div>
                <div><dt class="text-text-secondary">Delivered</dt><dd>{{ $stats['delivered'] }}</dd></div>
                <div><dt class="text-text-secondary">Cancelled</dt><dd>{{ $stats['cancelled'] }}</dd></div>
                <div><dt class="text-text-secondary">Returned</dt><dd>{{ $stats['returned'] }}</dd></div>
                <div><dt class="text-text-secondary">First order</dt><dd>{{ $day($stats['firstOrderAt']) }}</dd></div>
                <div><dt class="text-text-secondary">Latest order</dt><dd>{{ $day($stats['lastOrderAt']) }}</dd></div>
            </dl>
            <p class="mt-md"><a href="{{ route('admin.customers.orders', $customer->id) }}" class="inline-flex min-h-11 items-center text-primary hover:underline">View all orders (guest orders included)</a></p>
        </section>
    </div>

    {{-- Present only for staff who may see payments (05-admin-operations 5.7). --}}
    @isset($payment)
        <section class="mt-lg rounded border border-border bg-white p-lg" aria-labelledby="payment-heading" data-testid="payment-summary">
            <h2 id="payment-heading" class="font-semibold text-text-primary">Payments</h2>
            <dl class="mt-sm grid gap-sm text-sm sm:grid-cols-4">
                <div><dt class="text-text-secondary">bKash orders</dt><dd>{{ $payment['bkashOrders'] }}</dd></div>
                <div><dt class="text-text-secondary">COD orders</dt><dd>{{ $payment['codOrders'] }}</dd></div>
                <div><dt class="text-text-secondary">Paid so far</dt><dd class="font-semibold">{{ format_bdt($payment['paidAmount']) }}</dd></div>
                <div><dt class="text-text-secondary">Rejected payments</dt><dd>{{ $payment['rejectedPayments'] }}</dd></div>
            </dl>
        </section>
    @endisset

    @can('customer.update')
        <section class="mt-lg rounded border border-border bg-white p-lg" aria-labelledby="edit-heading">
            <h2 id="edit-heading" class="font-semibold text-text-primary">Correct contact details</h2>
            <p class="mt-xs text-sm text-text-secondary">The phone number and account type cannot be changed here. Moving a guest to a registered account is done by the customer, with a code sent to their phone.</p>
            <form method="POST" action="{{ route('admin.customers.update', $customer->id) }}" class="mt-md grid gap-md sm:grid-cols-2">
                @csrf @method('PATCH')
                <div>
                    <label for="full_name" class="block text-sm font-medium">Full name</label>
                    <input id="full_name" name="full_name" value="{{ old('full_name', $customer->full_name) }}" maxlength="255" required class="mt-xs block min-h-11 w-full rounded border border-border px-md">
                </div>
                <div>
                    <label for="email" class="block text-sm font-medium">Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email', $customer->email) }}" maxlength="255" class="mt-xs block min-h-11 w-full rounded border border-border px-md">
                </div>
                <div class="sm:col-span-2">
                    <label for="detailed_address" class="block text-sm font-medium">Detailed address</label>
                    <textarea id="detailed_address" name="detailed_address" rows="2" maxlength="500" required class="mt-xs block w-full rounded border border-border px-md py-sm">{{ old('detailed_address', $customer->detailed_address) }}</textarea>
                </div>
                <div>
                    <label for="postal_code" class="block text-sm font-medium">Postal code</label>
                    <input id="postal_code" name="postal_code" value="{{ old('postal_code', $customer->postal_code) }}" maxlength="20" class="mt-xs block min-h-11 w-full rounded border border-border px-md">
                </div>
                <div class="flex items-end">
                    <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">Save</button>
                </div>
            </form>
        </section>
    @endcan
@endsection
