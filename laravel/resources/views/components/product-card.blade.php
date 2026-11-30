{{--
    THE product card (13-homepage-cms §13.9). Every listing (category, search, related, later the CMS
    carousels) uses this one component; do not reimplement it per section. $product is a PublicProductSummary.
    The wishlist action (spec 09) is the shared <x-wishlist-button>.
--}}
@props(['product', 'eager' => false])

<article data-component="product-card" class="relative flex flex-col rounded border border-border bg-white p-md">
    <a href="{{ route('storefront.product', $product['slug']) }}" class="group block" aria-label="{{ $product['name'] }}">
        <div class="relative overflow-hidden rounded">
            <x-product-image :image="$product['primaryImage']" :alt="$product['name']" :eager="$eager" />
            @if ($product['isOutOfStock'])
                <span class="absolute left-sm top-sm rounded bg-secondary px-sm py-xs text-xs font-semibold text-white">Out of stock</span>
            @elseif ($product['discountPercent'])
                <span class="absolute left-sm top-sm rounded bg-primary px-sm py-xs text-xs font-semibold text-white">-{{ $product['discountPercent'] }}%</span>
            @endif
            @if ($product['isFeatured'])
                <span class="absolute right-sm top-sm rounded border border-border bg-white px-sm py-xs text-xs font-semibold text-text-primary">Featured</span>
            @endif
        </div>
        <h3 class="mt-md line-clamp-2 min-h-10 text-sm font-bold text-text-primary group-hover:text-primary">{{ $product['name'] }}</h3>
    </a>
    <div class="mt-sm">
        <x-price :price="$product['price']" :compare-at="$product['compareAtPrice']" />
    </div>
    <x-wishlist-button :slug="$product['slug']" class="mt-md" />
</article>
