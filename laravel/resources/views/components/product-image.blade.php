{{--
    One product image (spec 06; design skill: square 1:1, WebP, lazy below the fold, alt text, no broken icons).
    $image is the array from ProductImageService::present() (or null for "no image yet").
    $eager = true for the first gallery image (fetchpriority high, not lazy).
--}}
@props(['image' => null, 'sizes' => '(min-width: 1024px) 25vw, 50vw', 'eager' => false, 'alt' => null])

@if ($image && ! empty($image['url']))
    <img src="{{ $image['url'] }}"
         @if (! empty($image['srcset'])) srcset="{{ $image['srcset'] }}" sizes="{{ $sizes }}" @endif
         alt="{{ $alt ?? ($image['altText'] ?? '') }}"
         @if (! empty($image['width']) && ! empty($image['height'])) width="{{ $image['width'] }}" height="{{ $image['height'] }}" @endif
         @if ($eager) fetchpriority="high" @else loading="lazy" @endif
         decoding="async"
         {{ $attributes->class(['aspect-square w-full object-cover bg-surface']) }}>
@else
    <div role="img" aria-label="No image available" {{ $attributes->class(['flex aspect-square w-full items-center justify-center bg-surface text-sm text-text-secondary']) }}>No image</div>
@endif
