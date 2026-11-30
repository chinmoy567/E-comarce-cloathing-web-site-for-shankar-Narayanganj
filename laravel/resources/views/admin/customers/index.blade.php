@extends('layouts.admin')

@section('title', 'Customers')

@section('content')
    @php($tz = config('site.timezone', 'Asia/Dhaka'))

    <h1 class="text-2xl font-bold text-text-primary">Customers</h1>
    <p class="mt-sm text-sm text-text-secondary">Registered customers and guest references are the same kind of record. A guest who later registers keeps the same record and the same order history.</p>

    <form method="GET" action="{{ route('admin.customers.index') }}" class="mt-lg flex flex-wrap items-end gap-md">
        <div>
            <label for="q" class="block text-sm font-medium text-text-primary">Search</label>
            <input id="q" name="q" type="search" value="{{ $filters['q'] }}" maxlength="100" placeholder="Name, phone or email" class="mt-xs block min-h-11 rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
        </div>
        <div>
            <label for="account_type" class="block text-sm font-medium text-text-primary">Account type</label>
            <select id="account_type" name="account_type" class="mt-xs block min-h-11 rounded border border-border bg-white px-md">
                <option value="">All</option>
                <option value="REGISTERED" @selected($filters['account_type'] === 'REGISTERED')>Registered</option>
                <option value="GUEST" @selected($filters['account_type'] === 'GUEST')>Guest</option>
            </select>
        </div>
        <button type="submit" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active">Filter</button>
    </form>

    @if ($customers->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">No customers match.</p>
    @else
        <ul class="mt-2xl divide-y divide-border rounded border border-border bg-white" aria-label="Customers">
            @foreach ($customers as $customer)
                <li data-testid="customer-row">
                    <a href="{{ route('admin.customers.show', $customer->id) }}" class="flex min-h-11 flex-wrap items-center justify-between gap-sm px-lg py-md hover:bg-surface">
                        <span>
                            <span class="font-semibold text-text-primary">{{ $customer->full_name }}</span>
                            <span class="ml-xs rounded border border-border px-sm py-xs text-xs font-semibold text-text-secondary" data-badge="account">{{ $customer->account_type->value === 'GUEST' ? 'Guest' : 'Registered' }}</span>
                            <span class="block text-sm text-text-secondary">{{ $customer->phone_number }}@if ($customer->email) &middot; {{ $customer->email }}@endif</span>
                        </span>
                        <span class="text-sm text-text-secondary">{{ $customer->orders_count }} {{ $customer->orders_count === 1 ? 'order' : 'orders' }} &middot; since {{ $customer->created_at->setTimezone($tz)->format('j M Y') }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-lg">{{ $customers->links() }}</div>
    @endif
@endsection
