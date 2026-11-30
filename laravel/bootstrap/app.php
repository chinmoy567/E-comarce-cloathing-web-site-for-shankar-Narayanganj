<?php

use App\Exceptions\ErrorResponder;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\CacheControlHeader;
use App\Http\Middleware\EnforceLockout;
use App\Http\Middleware\LimitRequestBody;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\UseCustomerGuard;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ValidatePostSize;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: function () {
            // Back office (spec 03): same web group (session, CSRF), under /admin.
            Route::middleware('web')->group(base_path('routes/admin.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global order (spec 01): TrustProxies -> AssignRequestId -> SecurityHeaders -> LimitRequestBody.
        // TrustProxies trusts no proxy until the real one is configured (spec 23 O-5).
        // HandleCors stays, with config/cors.php allowing no origin (same-origin only).
        $middleware->use([
            InvokeDeferredCallbacks::class,
            TrustProxies::class,
            AssignRequestId::class,
            SecurityHeaders::class,
            // Baseline per-IP ceiling for every request, including paths that match no route (spec 04, §11.4).
            ThrottleRequests::class.':public-ceiling',
            LimitRequestBody::class,
            HandleCors::class,
            PreventRequestsDuringMaintenance::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
        ]);

        // web: EncryptCookies -> StartSession -> ShareErrorsFromSession -> ValidateCsrfToken (Laravel default).
        // Spec 04: `lockout:<limiter>` (back-off) runs just before `throttle:<limiter>` on a route.
        $middleware->alias(['lockout' => EnforceLockout::class, 'cache.header' => CacheControlHeader::class]);

        // Storefront routes use the customer guard by default; /admin routes switch to `admin` (UseAdminGuard).
        $middleware->web(append: [UseCustomerGuard::class]);

        // Meta sets _fbp and _fbc itself, unencrypted; the server forwards them to the Conversions API (spec 18, 6.5).
        $middleware->encryptCookies(except: ['_fbp', '_fbc']);

        // Signed-out staff go to the back-office login, signed-in staff skip it.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('admin', 'admin/*') ? route('admin.login') : route('auth.login'));
        $middleware->redirectUsersTo(fn (Request $request) => $request->is('admin', 'admin/*') ? route('admin.dashboard') : route('account.home'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The only place an exception becomes a response. Reporting (logging the full
        // exception with the request id) is unchanged; the client gets a safe message.
        $exceptions->render(function (Throwable $e, Request $request) {
            return app(ErrorResponder::class)->render($e, $request);
        });

        // Never copy a password back into a re-shown form.
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'new_password', 'new_password_confirmation']);

        // JSON for /api, and for any caller that asks for JSON (for example the admin "who am I" call).
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => ErrorResponder::isApi($request) || $request->expectsJson());
    })->create();
