@extends('layouts.admin')

@section('title', 'Add shipping zone')

@section('content')
    <a href="{{ route('admin.shipping.index') }}" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline">&larr; Shipping</a>
    <h1 class="text-2xl font-bold text-text-primary">Add shipping zone</h1>
    <p class="mt-xs text-sm text-text-secondary">A zone is a group of districts that share one delivery rate. The code cannot be changed after the zone is created.</p>

    <form method="POST" action="{{ route('admin.shipping.store') }}" x-data="submitOnce" x-on:submit="start" class="mt-lg grid gap-md rounded border border-border bg-white p-lg md:grid-cols-2">
        @csrf
        <x-field name="code" label="Code" maxlength="40" hint="Capital letters, digits and underscores, for example DHAKA_NORTH." />
        <x-field name="name" label="Name" maxlength="80" hint="Shown to customers at checkout." />
        <x-field name="sort_order" label="Display order" type="number" :required="false" inputmode="numeric" maxlength="5" value="0" />

        <div class="md:col-span-2">
            <h2 class="text-sm font-semibold text-text-primary">Delivery rate</h2>
            @include('admin.shipping._rate_fields', ['prefix' => 'rate.', 'current' => null])
        </div>

        @include('admin.shipping._district_rows', ['districts' => []])

        <div class="md:col-span-2 md:w-48"><x-button>Create zone</x-button></div>
    </form>
@endsection
