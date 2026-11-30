@extends('layouts.admin')

@section('title', 'Coupons')

@section('content')
    @php
        $tz = config('site.timezone', 'Asia/Dhaka');
        $badge = fn (string $s) => match ($s) {
            'ACTIVE' => 'border-success text-text-primary',
            'SCHEDULED' => 'border-primary text-primary',
            'EXPIRED', 'ARCHIVED' => 'border-border text-text-secondary',
            'DISABLED' => 'border-error text-error',
            default => 'border-border text-text-secondary',
        };
        $discount = fn ($c) => $c->discount_type->value === 'PERCENTAGE'
            ? rtrim(rtrim($c->discount_value, '0'), '.').'%'.($c->maximum_discount_amount ? ' (max '.format_bdt($c->maximum_discount_amount).')' : '')
            : format_bdt($c->discount_value);
    @endphp

    <div class="flex flex-wrap items-center justify-between gap-md">
        <h1 class="text-2xl font-bold text-text-primary">Coupons</h1>
        @can('coupon.create')
            <a href="{{ route('admin.coupons.create') }}" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">New coupon</a>
        @endcan
    </div>

    <form method="GET" action="{{ route('admin.coupons.index') }}" class="mt-lg flex flex-wrap items-end gap-md">
        <div>
            <label for="q" class="block text-sm font-medium text-text-primary">Search</label>
            <input id="q" name="q" type="search" value="{{ $filters['q'] }}" maxlength="100" placeholder="Code or name" class="mt-xs block min-h-11 rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
        </div>
        <div>
            <label for="status" class="block text-sm font-medium text-text-primary">Status</label>
            <select id="status" name="status" class="mt-xs block min-h-11 rounded border border-border bg-white px-md focus:border-primary">
                <option value="">All (not archived)</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status }}" @selected($filters['status'] === $status)>{{ ucfirst(strtolower($status)) }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="discount_type" class="block text-sm font-medium text-text-primary">Type</label>
            <select id="discount_type" name="discount_type" class="mt-xs block min-h-11 rounded border border-border bg-white px-md focus:border-primary">
                <option value="">All</option>
                <option value="PERCENTAGE" @selected($filters['discount_type'] === 'PERCENTAGE')>Percentage</option>
                <option value="FIXED_AMOUNT" @selected($filters['discount_type'] === 'FIXED_AMOUNT')>Fixed amount</option>
            </select>
        </div>
        <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active">Filter</button>
    </form>

    @if ($coupons->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No coupons match.</p>
    @else
        <div class="mt-2xl overflow-x-auto rounded border border-border bg-white">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-border text-text-secondary">
                    <tr>
                        <th scope="col" class="px-lg py-md">Code</th>
                        <th scope="col" class="px-lg py-md">Discount</th>
                        <th scope="col" class="px-lg py-md">Status</th>
                        <th scope="col" class="px-lg py-md">Starts</th>
                        <th scope="col" class="px-lg py-md">Ends</th>
                        <th scope="col" class="px-lg py-md">Used</th>
                        <th scope="col" class="px-lg py-md">Who</th>
                        <th scope="col" class="px-lg py-md">Created by</th>
                        <th scope="col" class="px-lg py-md">Created</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($coupons as $coupon)
                        @php($display = $coupon->displayStatus())
                        <tr class="border-b border-border align-top last:border-0" data-testid="coupon-row">
                            <td class="px-lg py-md"><a href="{{ route('admin.coupons.show', $coupon->id) }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline">{{ $coupon->code }}</a><span class="block text-xs text-text-secondary">{{ $coupon->name }}</span></td>
                            <td class="px-lg py-md text-text-primary">{{ $discount($coupon) }}</td>
                            <td class="px-lg py-md"><span class="inline-block rounded border px-sm py-xs text-xs font-semibold {{ $badge($display) }}" data-status="{{ $display }}">{{ ucfirst(strtolower($display)) }}</span></td>
                            <td class="whitespace-nowrap px-lg py-md text-text-secondary">{{ $coupon->starts_at->setTimezone($tz)->format('j M Y, g:i a') }}</td>
                            <td class="whitespace-nowrap px-lg py-md text-text-secondary">{{ $coupon->expires_at->setTimezone($tz)->format('j M Y, g:i a') }}</td>
                            <td class="whitespace-nowrap px-lg py-md text-text-primary">{{ $coupon->usage_count }} / {{ $coupon->usage_limit ?? 'no limit' }}</td>
                            <td class="px-lg py-md text-text-secondary">{{ $coupon->customer_eligibility->value === 'REGISTERED_CUSTOMERS_ONLY' ? 'Registered only' : 'Everyone' }}</td>
                            <td class="px-lg py-md text-text-secondary">{{ $coupon->creator?->user_identifier ?? '—' }}</td>
                            <td class="whitespace-nowrap px-lg py-md text-text-secondary">{{ $coupon->created_at->setTimezone($tz)->format('j M Y') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="mt-lg">{{ $coupons->links() }}</div>
    @endif
@endsection
