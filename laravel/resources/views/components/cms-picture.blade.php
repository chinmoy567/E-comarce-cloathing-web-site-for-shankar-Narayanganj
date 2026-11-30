{{--
    A CMS banner image (13-homepage-cms §13.11): desktop and mobile are independent, and when only one is supplied it
    serves both. Explicit width/height keep the layout from shifting while it loads; the first section is high
    priority, everything below the fold is lazy. alt is the section title, or "" when the image is decorative.
--}}
@props(['desktop' => null, 'mobile' => null, 'alt' => '', 'eager' => false, 'width' => 1600, 'height' => 600])

@php
    $desktopSrc = $desktop ?: $mobile;
    $mobileSrc = $mobile ?: $desktop;
@endphp

@if ($desktopSrc)
    <picture>
        <source media="(min-width: 768px)" srcset="{{ $desktopSrc }}">
        <img src="{{ $mobileSrc }}" alt="{{ $alt }}" width="{{ $width }}" height="{{ $height }}"
             @if ($eager) fetchpriority="high" @else loading="lazy" @endif decoding="async"
             {{ $attributes->class(['h-auto w-full bg-surface object-cover']) }}>
    </picture>
@endif
