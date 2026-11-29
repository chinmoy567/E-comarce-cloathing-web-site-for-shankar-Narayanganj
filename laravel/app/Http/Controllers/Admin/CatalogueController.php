<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Conflict;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\RedirectResponse;

/**
 * Shared by the catalogue pages. A refused business rule (409: category not empty, product ordered,
 * last variant ...) goes back to the page as a message under the `catalogue` key, not an error page.
 */
abstract class CatalogueController extends Controller
{
    protected function done(Closure $work, string $message, ?string $to = null): RedirectResponse
    {
        try {
            $work();
        } catch (Conflict $e) {
            return back()->withInput()->withErrors(['catalogue' => $e->getMessage()]);
        }

        return ($to !== null ? redirect($to) : back())->with('status', $message);
    }
}
