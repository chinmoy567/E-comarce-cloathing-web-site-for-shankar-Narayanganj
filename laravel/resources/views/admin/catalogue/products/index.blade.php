@extends('layouts.admin')

@section('title', 'Products')

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-md">
        <h1 class="text-2xl font-bold text-text-primary">Products</h1>
        @can('product.create')
            <a href="{{ route('admin.catalogue.products.create') }}" class="inline-flex min-h-11 items-center rounded bg-primary px-lg font-semibold text-white hover:bg-primary-hover active:bg-primary-active">Add product</a>
        @endcan
    </div>

    <form method="GET" action="{{ route('admin.catalogue.products.index') }}" class="mt-lg grid gap-sm rounded border border-border bg-white p-lg md:grid-cols-4">
        <div class="md:col-span-4">
            <label for="q" class="block text-xs font-semibold text-text-primary">Search by name, SKU or link</label>
            <input id="q" name="q" type="search" value="{{ $filters['q'] ?? '' }}" maxlength="100" class="mt-xs block min-h-11 w-full rounded border border-border px-md text-base focus:border-2 focus:border-primary focus:outline-none">
        </div>
        <div>
            <label for="category_id" class="block text-xs font-semibold text-text-primary">Category</label>
            <select id="category_id" name="category_id" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                <option value="">All</option>
                @foreach ($categories as $category)
                    <option value="{{ $category->id }}" @selected(($filters['category_id'] ?? null) === $category->id)>{{ $category->parent_id ? '— ' : '' }}{{ $category->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="status" class="block text-xs font-semibold text-text-primary">Visibility</label>
            <select id="status" name="status" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                <option value="">All</option>
                <option value="ACTIVE" @selected(($filters['status'] ?? null) === 'ACTIVE')>Active</option>
                <option value="INACTIVE" @selected(($filters['status'] ?? null) === 'INACTIVE')>Inactive</option>
            </select>
        </div>
        <div>
            <label for="stock" class="block text-xs font-semibold text-text-primary">Stock</label>
            <select id="stock" name="stock" class="mt-xs block min-h-11 w-full rounded border border-border bg-white px-md text-base focus:border-2 focus:border-primary focus:outline-none">
                <option value="">All</option>
                <option value="out" @selected(($filters['stock'] ?? null) === 'out')>Out of stock</option>
            </select>
        </div>
        <div class="self-end"><button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded border border-primary px-lg font-semibold text-primary hover:bg-primary hover:text-white">Search</button></div>
    </form>

    @if ($products->isEmpty())
        <p class="mt-2xl rounded border border-border bg-white p-lg text-text-secondary">
            @if ($filters !== []) No products match this search. @else No products yet. @can('product.create') Add the first one. @endcan @endif
        </p>
    @else
        <ul class="mt-2xl divide-y divide-border rounded border border-border bg-white">
            @foreach ($products as $product)
                @php($image = $product->images->first())
                <li>
                    <a href="{{ route('admin.catalogue.products.show', $product->id) }}" class="flex min-h-20 items-center gap-md p-md hover:bg-surface" data-testid="product-row">
                        @if ($image)
                            <img src="{{ $image->url() }}" alt="{{ $image->alt_text }}" width="60" height="60" loading="lazy" class="h-[60px] w-[60px] shrink-0 rounded border border-border object-cover">
                        @else
                            <span class="flex h-[60px] w-[60px] shrink-0 items-center justify-center rounded border border-border bg-surface text-xs text-text-secondary">No image</span>
                        @endif
                        <span class="min-w-0 grow">
                            <span class="block truncate text-sm font-semibold text-text-primary">{{ $product->name }}</span>
                            <span class="block text-sm text-primary">৳ {{ number_format((float) $product->base_price, 2) }}</span>
                            <span class="block text-xs text-text-secondary">{{ $product->totalStock() }} in stock · {{ $product->variants_count }} {{ \Illuminate\Support\Str::plural('variant', $product->variants_count) }} · {{ $product->category?->name }}</span>
                        </span>
                        <span class="flex shrink-0 flex-col items-end gap-xs text-xs font-semibold">
                            <span class="{{ $product->status->value === 'ACTIVE' ? 'text-accent' : 'text-text-secondary' }}">{{ $product->status->value === 'ACTIVE' ? 'Active' : 'Inactive' }}</span>
                            @if ($product->is_featured)<span class="text-info">Featured</span>@endif
                            @if ($product->isOutOfStock())<span class="text-error">Out of stock</span>@endif
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>

        <div class="mt-lg">{{ $products->links() }}</div>
    @endif
@endsection
