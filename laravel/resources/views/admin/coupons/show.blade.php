@extends('layouts.admin')

@section('title', 'Coupon '.$coupon->code)

@section('content')
    @php
        $tz = config('site.timezone', 'Asia/Dhaka');
        $display = $coupon->displayStatus();
    @endphp

    <a href="{{ route('admin.coupons.index') }}" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline">&larr; Coupons</a>
    <div class="flex flex-wrap items-center gap-md">
        <h1 class="text-2xl font-bold text-text-primary">{{ $coupon->code }}</h1>
        <span class="inline-block rounded border border-border px-sm py-xs text-xs font-semibold text-text-primary" data-status="{{ $display }}">{{ ucfirst(strtolower($display)) }}</span>
    </div>
    <p class="mt-xs text-sm text-text-secondary">{{ $coupon->name }}</p>

    <section aria-label="Usage" class="mt-lg grid gap-md rounded border border-border bg-white p-lg sm:grid-cols-3">
        <div>
            <p class="text-xs text-text-secondary">Times used</p>
            <p class="text-lg font-bold text-text-primary" data-usage>{{ $coupon->usage_count }} / {{ $coupon->usage_limit ?? 'no limit' }}</p>
        </div>
        <div>
            <p class="text-xs text-text-secondary">Different customers</p>
            <p class="text-lg font-bold text-text-primary">{{ $distinctCustomers }}</p>
        </div>
        <div>
            <p class="text-xs text-text-secondary">Created by</p>
            <p class="text-sm text-text-primary">{{ $coupon->creator?->user_identifier ?? '—' }}, {{ $coupon->created_at->setTimezone($tz)->format('j M Y, g:i a') }}</p>
            <p class="text-xs text-text-secondary">Last changed by {{ $coupon->updater?->user_identifier ?? '—' }}, {{ $coupon->updated_at->setTimezone($tz)->format('j M Y, g:i a') }}</p>
        </div>
    </section>

    <div class="mt-lg flex flex-wrap gap-md">
        @can('coupon.usage.view')
            <a href="{{ route('admin.coupons.usages', $coupon->id) }}" class="inline-flex min-h-11 items-center rounded border border-border bg-white px-lg font-semibold text-text-primary hover:bg-surface">View usage</a>
        @endcan

        @if (! $coupon->is_archived)
            @can('coupon.status')
                @if ($coupon->status->value === 'ACTIVE')
                    <form method="POST" action="{{ route('admin.coupons.status', $coupon->id) }}">@csrf <input type="hidden" name="status" value="DISABLED">
                        <button type="submit" class="inline-flex min-h-11 items-center rounded border border-error bg-white px-lg font-semibold text-error hover:bg-surface">Deactivate</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.coupons.status', $coupon->id) }}">@csrf <input type="hidden" name="status" value="ACTIVE">
                        <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover">Activate</button>
                    </form>
                @endif
            @endcan
        @endif

        @can('coupon.delete')
            <form method="POST" action="{{ route('admin.coupons.destroy', $coupon->id) }}" x-data="confirmFirst" x-on:submit="ask"
                  data-confirm="{{ $coupon->usage_count > 0 ? 'This coupon has been used, so it will be archived, not deleted.' : 'Delete this coupon? This cannot be undone.' }}">
                @csrf @method('DELETE')
                <button type="submit" class="inline-flex min-h-11 items-center rounded border border-border bg-white px-lg font-semibold text-text-secondary hover:bg-surface">{{ $coupon->usage_count > 0 || $coupon->is_archived ? 'Archive' : 'Delete' }}</button>
            </form>
        @endcan
    </div>

    @if ($coupon->is_archived)
        <p class="mt-lg rounded border border-border bg-white p-lg text-sm text-text-secondary">This coupon is archived. Customers cannot use it, and it can no longer be edited. Past orders keep their record.</p>
    @else
        @can('coupon.update')
            <h2 class="mt-2xl text-lg font-semibold text-text-primary">Edit coupon</h2>
            @include('admin.coupons._form', ['coupon' => $coupon, 'action' => route('admin.coupons.update', $coupon->id), 'method' => 'PATCH', 'submit' => 'Save changes'])
        @endcan
    @endif

    @if ($history->isNotEmpty())
        <h2 class="mt-2xl text-lg font-semibold text-text-primary">History</h2>
        <ul class="mt-sm divide-y divide-border rounded border border-border bg-white text-sm">
            @foreach ($history as $entry)
                <li class="flex flex-wrap justify-between gap-sm px-lg py-md">
                    <span class="font-medium text-text-primary">{{ str_replace('_', ' ', $entry->action) }}</span>
                    <span class="text-text-secondary">{{ $entry->created_at->setTimezone($tz)->format('j M Y, g:i a') }}</span>
                </li>
            @endforeach
        </ul>
    @endif
@endsection
