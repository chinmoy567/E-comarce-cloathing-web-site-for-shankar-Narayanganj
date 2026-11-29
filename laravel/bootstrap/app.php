<?php

use App\Exceptions\ErrorResponder;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\LimitRequestBody;
use App\Http\Middleware\SecurityHeaders;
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

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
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
            LimitRequestBody::class,
            HandleCors::class,
            PreventRequestsDuringMaintenance::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
        ]);

        // web: EncryptCookies -> StartSession -> ShareErrorsFromSession -> ValidateCsrfToken (Laravel default).
        // Rate limiters for web and api groups are appended here by spec 04.
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The only place an exception becomes a response. Reporting (logging the full
        // exception with the request id) is unchanged; the client gets a safe message.
        $exceptions->render(function (Throwable $e, Request $request) {
            return app(ErrorResponder::class)->render($e, $request);
        });

        $exceptions->shouldRenderJsonWhen(fn (Request $request) => ErrorResponder::isApi($request));
    })->create();
