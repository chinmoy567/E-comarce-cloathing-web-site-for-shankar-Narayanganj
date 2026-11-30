@extends('layouts.admin')

@section('title', 'Products report')

@section('content')
    @php
        $url = fn (array $params) => route('admin.reports.products', array_merge(request()->query(), $params));
        $dirOf = fn (array $active, string $col) => $active[0] === $col ? $active[1] : null;
        $next = fn (array $active, string $col) => $active[0] === $col && $active[1] === 'desc' ? 'asc' : 'desc';
        $nextStock = fn (string $col) => $stockSort[0] === $col && $stockSort[1] === 'asc' ? 'desc' : 'asc';
        $canEdit = auth('admin')->user()->can('product.update');

        $perfCols = [
            ['key' => 'productName', 'label' => 'Product'],
            ['key' => 'unitsSold', 'label' => 'Units sold', 'type' => 'int', 'sort' => $url(['sort' => 'unitsSold', 'order' => $next($performanceSort, 'unitsSold'), 'page' => null]), 'dir' => $dirOf($performanceSort, 'unitsSold')],
            ['key' => 'revenue', 'label' => 'Revenue', 'type' => 'money', 'sort' => $url(['sort' => 'revenue', 'order' => $next($performanceSort, 'revenue'), 'page' => null]), 'dir' => $dirOf($performanceSort, 'revenue')],
            ['key' => 'orderCount', 'label' => 'Orders', 'type' => 'int', 'sort' => $url(['sort' => 'orderCount', 'order' => $next($performanceSort, 'orderCount'), 'page' => null]), 'dir' => $dirOf($performanceSort, 'orderCount')],
        ];
        $perfRows = array_map(fn ($r) => $r + ($canEdit ? ['_href' => route('admin.catalogue.products.show', $r['productId'])] : []), $performance['data']);

        $stateLabel = ['IN_STOCK' => 'In stock', 'LOW_STOCK' => 'Low stock', 'OUT_OF_STOCK' => 'Out of stock'];
        $stockRows = array_map(fn ($r) => $r + ['state' => $stateLabel[$r['stockState']]] + ($canEdit ? ['_href' => route('admin.catalogue.products.show', $r['productId'])] : []), $stock['data']);
        $stockCols = [
            ['key' => 'productName', 'label' => 'Product', 'sort' => $url(['stock_sort' => 'productName', 'stock_order' => $nextStock('productName'), 'stock_page' => null]), 'dir' => $dirOf($stockSort, 'productName')],
            ['key' => 'variantLabel', 'label' => 'Variant'],
            ['key' => 'sku', 'label' => 'SKU'],
            ['key' => 'stockQuantity', 'label' => 'In stock', 'type' => 'int', 'sort' => $url(['stock_sort' => 'stockQuantity', 'stock_order' => $nextStock('stockQuantity'), 'stock_page' => null]), 'dir' => $dirOf($stockSort, 'stockQuantity')],
            ['key' => 'lowStockThreshold', 'label' => 'Low-stock level', 'type' => 'int'],
            ['key' => 'state', 'label' => 'State'],
        ];
        $filters = ['all' => 'All', 'out_of_stock' => 'Out of stock', 'low_stock' => 'Low stock'];
    @endphp

    @include('admin.reports.partials.tabs')

    <section aria-label="Best-selling products" class="mt-2xl">
        <x-admin.reports.header title="Product performance" :meta="$performance['meta']" :range="$range" :export-report="$exportReport" />
        <p class="mt-xs text-sm text-text-secondary">Units and revenue from Delivered orders. Sort by units sold to see the best sellers.</p>
        <x-admin.reports.table :columns="$perfCols" :rows="$perfRows" caption="Product performance (delivered orders)" empty-text="No delivered orders in this period." />
        <x-admin.reports.pagination :paginator="$performancePager" />
    </section>

    <section aria-label="Stock" class="mt-3xl">
        <x-admin.reports.header title="Stock" :meta="$stock['meta']" :range="$range" :export-report="\App\Enums\ReportName::PRODUCTS_STOCK" />
        <p class="mt-xs text-sm text-text-secondary">Current stock, not limited to the date range. Out of stock and low stock are worked out from the quantity and each variant's own low-stock level.</p>

        <nav aria-label="Stock filter" class="mt-md flex flex-wrap gap-sm">
            @foreach ($filters as $key => $label)
                <a href="{{ $url(['stock_filter' => $key, 'stock_page' => null]) }}" @if ($stockFilter === $key) aria-current="true" @endif
                   class="inline-flex min-h-11 items-center rounded border px-lg text-sm {{ $stockFilter === $key ? 'border-secondary bg-secondary font-semibold text-white' : 'border-border bg-white text-text-primary hover:bg-surface' }}">{{ $label }}</a>
            @endforeach
        </nav>

        <x-admin.reports.table :columns="$stockCols" :rows="$stockRows" caption="Stock by variant" empty-text="No variants match this filter." />
        <x-admin.reports.pagination :paginator="$stockPager" />
    </section>
@endsection
