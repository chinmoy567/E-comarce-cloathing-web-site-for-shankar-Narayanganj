{{-- A responsive grid of <x-product-card>: 2 columns on a phone, 3 on a tablet, 4 on a desktop, 8px gap. --}}
@props(['products'])

<ul class="grid grid-cols-2 gap-sm md:grid-cols-3 lg:grid-cols-4">
    @foreach ($products as $product)
        <li class="min-w-0"><x-product-card :product="$product" :eager="$loop->index < 2" /></li>
    @endforeach
</ul>
