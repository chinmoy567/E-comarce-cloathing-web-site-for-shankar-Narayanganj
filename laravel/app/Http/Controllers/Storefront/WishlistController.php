<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\WishlistItemRequest;
use App\Services\Cart\WishlistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Wishlist (spec 09). Behind auth:customer: a signed-out visitor is sent to sign in and brought back. */
final class WishlistController extends Controller
{
    public function __construct(private readonly WishlistService $wishlist) {}

    public function index(Request $request): View
    {
        return view('storefront.account.wishlist', ['products' => $this->wishlist->list($request->user('customer'))]);
    }

    public function store(WishlistItemRequest $request): RedirectResponse|JsonResponse
    {
        $this->wishlist->add($request->user('customer'), $request->validated('slug'));

        return $this->done($request, true);
    }

    public function destroy(Request $request, string $slug): RedirectResponse|JsonResponse
    {
        $this->wishlist->remove($request->user('customer'), $slug);

        return $this->done($request, false);
    }

    private function done(Request $request, bool $saved): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['data' => ['saved' => $saved]]);
        }

        return back()->with('status', $saved ? 'Saved to your wishlist.' : 'Removed from your wishlist.');
    }
}
