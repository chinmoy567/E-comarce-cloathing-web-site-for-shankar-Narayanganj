{{--
    Add to / remove from the wishlist (spec 09, 13-homepage-cms §13.9). A plain form post, so it works without JavaScript.
    A signed-out visitor is sent to sign in and brought back (the auth middleware); browsing is never blocked.
--}}
@props(['slug'])

@php($saved = app(\App\Services\Cart\WishlistService::class)->has(auth('customer')->user(), $slug))

@if ($saved)
    <form method="POST" action="{{ route('account.wishlist.destroy', $slug) }}" {{ $attributes }}>
        @csrf @method('DELETE')
        <button type="submit" data-action="wishlist" class="inline-flex min-h-11 w-full items-center justify-center rounded border-2 border-primary bg-primary px-lg text-sm font-semibold text-white">Remove from Wishlist</button>
    </form>
@else
    <form method="POST" action="{{ route('account.wishlist.store') }}" {{ $attributes }}>
        @csrf
        <input type="hidden" name="slug" value="{{ $slug }}">
        <button type="submit" data-action="wishlist" class="inline-flex min-h-11 w-full items-center justify-center rounded border-2 border-primary bg-white px-lg text-sm font-semibold text-primary hover:bg-primary hover:text-white">Add to Wishlist</button>
    </form>
@endif
