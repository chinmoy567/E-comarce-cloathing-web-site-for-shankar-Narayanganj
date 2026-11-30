@extends('layouts.admin')

@section('title', 'Usage of '.$coupon->code)

@section('content')
    @php($tz = config('site.timezone', 'Asia/Dhaka'))

    <a href="{{ route('admin.coupons.show', $coupon->id) }}" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline">&larr; {{ $coupon->code }}</a>
    <h1 class="text-2xl font-bold text-text-primary">Usage of {{ $coupon->code }}</h1>
    <p class="mt-xs text-sm text-text-secondary">Used {{ $coupon->usage_count }} {{ $coupon->usage_count === 1 ? 'time' : 'times' }}{{ $coupon->usage_limit ? ' of '.$coupon->usage_limit : '' }}.</p>

    @if ($usages->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">This coupon has not been used yet.</p>
    @else
        <div class="mt-lg overflow-x-auto rounded border border-border bg-white">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-border text-text-secondary">
                    <tr>
                        <th scope="col" class="px-lg py-md">Order</th>
                        <th scope="col" class="px-lg py-md">Discount</th>
                        <th scope="col" class="px-lg py-md">Used</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($usages as $usage)
                        <tr class="border-b border-border last:border-0" data-testid="usage-row">
                            <td class="px-lg py-md font-medium text-text-primary">{{ $usage->order?->order_number ?? '—' }}</td>
                            <td class="px-lg py-md text-text-primary">{{ format_bdt($usage->discount_amount) }}</td>
                            <td class="whitespace-nowrap px-lg py-md text-text-secondary">{{ $usage->used_at->setTimezone($tz)->format('j M Y, g:i a') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-lg">{{ $usages->links() }}</div>
    @endif
@endsection
