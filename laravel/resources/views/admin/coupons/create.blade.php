@extends('layouts.admin')

@section('title', 'New coupon')

@section('content')
    <a href="{{ route('admin.coupons.index') }}" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline">&larr; Coupons</a>
    <h1 class="text-2xl font-bold text-text-primary">New coupon</h1>
    <p class="mt-xs text-sm text-text-secondary">A new coupon is saved as a draft. Customers cannot use it until it is activated.</p>

    @include('admin.coupons._form', ['coupon' => null, 'action' => route('admin.coupons.store'), 'method' => 'POST', 'submit' => 'Create coupon'])
@endsection
