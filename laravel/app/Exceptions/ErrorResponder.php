<?php

namespace App\Exceptions;

use App\Support\ApiResponse;
use App\Support\RequestId;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns any exception into the response the client sees (spec 01). Called only
 * from bootstrap/app.php. Logging is separate (Laravel's reporter) and keeps the
 * full exception; the client only ever gets a code and a safe message.
 */
final class ErrorResponder
{
    public const GENERIC_MESSAGE = 'An unexpected error occurred.';

    /** Safe messages for framework HTTP errors, by status. */
    private const HTTP_ERRORS = [
        400 => ['BAD_REQUEST', 'The request could not be processed.'],
        401 => ['UNAUTHORIZED', 'Authentication required.'],
        403 => ['FORBIDDEN', 'You do not have permission to perform this action.'],
        404 => ['NOT_FOUND', 'The requested resource was not found.'],
        405 => ['METHOD_NOT_ALLOWED', 'This method is not allowed for this address.'],
        413 => ['PAYLOAD_TOO_LARGE', 'The request is too large.'],
        419 => ['CSRF_TOKEN_MISMATCH', 'Your session has expired. Please refresh the page and try again.'],
        429 => ['RATE_LIMITED', 'Too many requests. Please try again later.'],
        503 => ['SERVICE_UNAVAILABLE', 'The service is temporarily unavailable. Please try again shortly.'],
    ];

    public static function isApi(Request $request): bool
    {
        return $request->is('api', 'api/*');
    }

    /** Returns null for web requests Laravel should render itself (redirects, error views). */
    public function render(Throwable $e, Request $request): ?Response
    {
        if (self::isApi($request) || $request->expectsJson()) {
            return $this->renderJson($e, $request);
        }

        return $this->renderWeb($e, $request);
    }

    private function renderJson(Throwable $e, Request $request): Response
    {
        [$status, $code, $message, $details, $headers] = $this->describe($e);

        return ApiResponse::error($code, $message, $status, RequestId::for($request), $details, $headers);
    }

    private function renderWeb(Throwable $e, Request $request): ?Response
    {
        if ($e instanceof ValidationFailed) {
            $errors = [];
            foreach ($e->details() as $detail) {
                $errors[$detail['field']][] = $detail['message'];
            }

            return back()->withInput()->withErrors($errors ?: ['form' => $e->getMessage()]);
        }

        if ($e instanceof AppException) {
            $status = $e->status();
            $view = view()->exists("errors.{$status}") ? "errors.{$status}" : 'errors.generic';
            // A ServiceUnavailable message is written for the client ("Delivery charge is not configured."), so it is shown as-is.
            $message = $status >= 500 && ! $e instanceof ServiceUnavailable ? self::GENERIC_MESSAGE : $e->getMessage();

            return response()->view($view, ['status' => $status, 'message' => $message], $status, $e->headers());
        }

        // ValidationException redirects back, AuthenticationException goes to login,
        // HTTP errors use resources/views/errors/{status}.blade.php.
        return null;
    }

    /** @return array{int, string, string, list<array{field: string, message: string}>, array} */
    private function describe(Throwable $e): array
    {
        if ($e instanceof AppException) {
            $status = $e->status();
            // A ServiceUnavailable message is written for the client ("Delivery charge is not configured."), so it is shown as-is.
            $message = $status >= 500 && ! $e instanceof ServiceUnavailable ? self::GENERIC_MESSAGE : $e->getMessage();

            return [$status, $e->clientCode(), $message, $e->details(), $e->headers()];
        }

        if ($e instanceof ValidationException) {
            $details = [];
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $details[] = ['field' => (string) $field, 'message' => (string) $message];
                }
            }

            // 400 (not Laravel's 422) keeps the existing API contract.
            return [400, 'VALIDATION_ERROR', 'The given data was invalid.', $details, []];
        }

        if ($e instanceof AuthenticationException) {
            return [401, 'UNAUTHORIZED', 'Authentication required.', [], []];
        }

        if ($e instanceof PostTooLargeException) {
            return [413, 'PAYLOAD_TOO_LARGE', 'The request is too large.', [], []];
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $headers = array_intersect_key($e->getHeaders(), array_flip(['Retry-After', 'Allow']));

            if ($status < 500 && isset(self::HTTP_ERRORS[$status])) {
                [$code, $message] = self::HTTP_ERRORS[$status];

                return [$status, $code, $message, [], $headers];
            }

            if ($status === 503) {
                [$code, $message] = self::HTTP_ERRORS[503];

                return [503, $code, $message, [], $headers];
            }

            if ($status < 500) {
                return [$status, 'BAD_REQUEST', 'The request could not be processed.', [], $headers];
            }
        }

        return [500, 'INTERNAL_ERROR', self::GENERIC_MESSAGE, [], []];
    }
}
