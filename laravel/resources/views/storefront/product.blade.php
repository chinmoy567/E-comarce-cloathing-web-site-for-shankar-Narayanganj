@extends('layouts.storefront')

@php
    $crumbs = collect($product['breadcrumbs'])->map(fn ($c) => ['name' => $c['name'], 'url' => route('storefront.category', $c['slug'])])
        ->push(['name' => $product['name'], 'url' => null])->all();
    $descriptionText = filled($product['description'])
        ? \Illuminate\Support\Str::of($product['description'])->stripTags()->squish()->limit(160)->toString()
        : $product['name'].' at '.config('site.name').'. '.format_bdt($product['price']).'.';
    $images = $product['images'];
    $hasAttributes = count($product['attributes']) > 0;
@endphp

@section('title', $product['name'])

@push('seo')
    <x-seo :title="$product['name']" :description="$descriptionText" :canonical="$canonical" :image="$product['primaryImage']['url'] ?? null"
           type="product" :json-ld="$jsonLd" />
@endpush

@section('content')
    {{-- spec 18: the product page is the only place ViewContent fires (13-homepage-cms 13.16). --}}
    @if ($metaContentId)
    <x-track-event :name="\App\Enums\MetaEvent::VIEW_CONTENT->value" :payload="['contentIds' => [$metaContentId], 'contents' => [['id' => $metaContentId, 'quantity' => 1]], 'contentName' => $product['name'], 'value' => $product['price'], 'currency' => \App\Support\MetaEventContract::CURRENCY]" />
    @endif
    <div class="mx-auto max-w-page px-lg py-lg">
        <x-breadcrumbs :items="$crumbs" />

        <div class="mt-lg grid gap-2xl md:grid-cols-2">
            {{-- Gallery: full-width square, swipeable with CSS scroll-snap; dots only when there is more than one image. --}}
            <div x-data="gallery">
                @if (count($images) > 0)
                    <div x-ref="track" x-on:scroll.passive="onScroll" tabindex="0" aria-label="Product images"
                         class="flex snap-x snap-mandatory overflow-x-auto rounded border border-border [scrollbar-width:none]">
                        @foreach ($images as $image)
                            <div class="w-full shrink-0 snap-center">
                                <x-product-image :image="$image" :alt="$image['altText'] ?: $product['name']" sizes="(min-width: 768px) 50vw, 100vw" :eager="$loop->first" />
                            </div>
                        @endforeach
                    </div>
                    @if (count($images) > 1)
                        <div class="mt-md flex justify-center gap-sm" aria-hidden="true">
                            @foreach ($images as $image)
                                <span data-dot class="size-2 rounded-full {{ $loop->first ? 'bg-primary' : 'bg-border' }}"></span>
                            @endforeach
                        </div>
                    @endif
                @else
                    <x-product-image :image="null" class="rounded border border-border" />
                @endif
            </div>

            <div x-data="variantSelector"
                 data-variants="{{ json_encode($product['variants']) }}"
                 data-links="{{ json_encode($whatsapp) }}"
                 data-attribute-count="{{ count($product['attributes']) }}">
                <h1 class="text-xl font-bold text-text-primary">{{ $product['name'] }}</h1>

                <div class="mt-md flex flex-wrap items-baseline gap-x-md gap-y-xs">
                    <span data-price class="text-lg font-bold text-primary">{{ format_bdt($product['price']) }}</span>
                    <span data-compare-at class="text-sm text-text-secondary line-through" @unless ($product['compareAtPrice']) hidden @endunless>{{ $product['compareAtPrice'] ? format_bdt($product['compareAtPrice']) : '' }}</span>
                    @if ($product['discountPercent'])
                        <span class="rounded bg-primary px-sm py-xs text-xs font-semibold text-white">-{{ $product['discountPercent'] }}%</span>
                    @endif
                </div>
                <p class="mt-sm">
                    <span data-stock data-out="{{ $product['isOutOfStock'] ? '1' : '0' }}" class="text-sm font-semibold {{ $product['isOutOfStock'] ? 'text-error' : 'text-accent' }}">{{ $product['isOutOfStock'] ? 'Out of stock' : 'In stock' }}</span>
                </p>

                @foreach ($product['attributes'] as $attribute)
                    <fieldset class="mt-lg">
                        <legend class="text-sm font-semibold text-text-primary">{{ $attribute['name'] }}</legend>
                        <div class="mt-sm flex flex-wrap gap-sm">
                            @foreach ($attribute['values'] as $value)
                                <button type="button" data-option data-attribute="{{ $loop->parent->index }}" data-value="{{ $value['id'] }}" aria-pressed="false"
                                        x-on:click="pick"
                                        class="inline-flex min-h-11 min-w-11 items-center justify-center rounded border border-primary bg-white px-md text-sm font-semibold text-primary">{{ $value['value'] }}</button>
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach

                {{-- Stock-driven action row (12-whatsapp-contact §12.3): in stock = Buy Now + WhatsApp, out of stock = Add to Wishlist + WhatsApp. --}}
                <div class="mt-2xl flex flex-col gap-sm md:flex-row" data-actions>
                    @if ($product['isOutOfStock'])
                        <x-wishlist-button :slug="$product['slug']" class="w-full md:w-auto md:flex-1" />
                    @else
                        {{-- Add to Cart (spec 09). Works without JavaScript for a one-variant product; otherwise the picker fills in the variant. --}}
                        <form method="POST" action="{{ route('cart.items.add') }}" x-on:submit.prevent="addToCart" class="w-full md:w-auto md:flex-1">
                            @csrf
                            {{-- Spec 18 attaches the AddToCart event after a successful add. --}}
                            <input type="hidden" name="variant_id" data-variant-input value="{{ $hasAttributes ? '' : ($product['variants'][0]['id'] ?? '') }}">
                            <input type="hidden" name="quantity" value="1">
                            <button type="submit" data-action="add-to-cart" @if ($hasAttributes) disabled aria-disabled="true" @endif
                                    class="inline-flex min-h-12 w-full items-center justify-center rounded border-2 border-primary bg-white px-lg text-sm font-bold text-primary hover:bg-primary hover:text-white disabled:opacity-60">Add to Cart</button>
                        </form>
                        <button type="button" data-action="buy-now" x-on:click="buyNow" data-checkout-url="{{ route('checkout') }}" @if ($hasAttributes) disabled aria-disabled="true" @endif
                                class="inline-flex min-h-12 w-full items-center justify-center rounded bg-primary px-lg text-sm font-bold text-white disabled:opacity-60 md:w-auto md:flex-1">Buy Now</button>
                    @endif
                    <x-whatsapp-chat-button :href="$whatsapp['default']" />
                </div>
                @unless ($product['isOutOfStock'])
                    <p role="status" aria-live="polite" x-show="message" x-cloak class="mt-sm text-sm" x-bind:class="messageClass">
                        <span x-text="message"></span>
                        <a x-show="added" x-cloak href="{{ route('cart') }}" class="ml-sm font-semibold text-primary underline">View cart</a>
                    </p>
                @endunless

                @if (filled($product['description']))
                    <details class="mt-2xl rounded border border-border bg-white" open>
                        <summary class="min-h-11 cursor-pointer px-lg py-md text-sm font-bold text-text-primary">Description</summary>
                        {{-- Sanitized when it was stored (spec 04/05); the only field printed unescaped. --}}
                        <div class="px-lg pb-lg text-sm leading-relaxed text-text-secondary [&_a]:text-primary [&_li]:ml-lg [&_li]:list-disc [&_p]:mt-sm">{!! $product['description'] !!}</div>
                    </details>
                @endif
                @isset($product['sku'])
                    <p class="mt-lg text-xs text-text-secondary">Product ID: {{ $product['sku'] }}</p>
                @endisset
            </div>
        </div>

        @if ($related->isNotEmpty())
            <section class="mt-3xl" aria-labelledby="related">
                <h2 id="related" class="text-lg font-bold text-text-primary">You may also like</h2>
                <div class="mt-lg"><x-product-grid :products="$related" /></div>
            </section>
        @endif
    </div>
@endsection
