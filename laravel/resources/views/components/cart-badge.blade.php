{{--
    The item-count bubble on the cart icon. $count comes from the server at render time; the Alpine component
    only shows a newer count when this browser changed the cart after the version this page was rendered at (a page can sit in the browser cache for 60 s).
--}}
@props(['count' => 0, 'version' => 0])

<span x-data="cartBadge" data-count="{{ (int) $count }}" data-version="{{ (int) $version }}"
      x-on:cart-updated.window="update" x-show="visible" @if ((int) $count === 0) x-cloak hidden @endif
      class="absolute -right-xs -top-xs inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-xs text-[10px] font-bold leading-none text-white">
    <span x-text="label">{{ (int) $count > 99 ? '99+' : (int) $count }}</span><span class="sr-only"> items in cart</span>
</span>
