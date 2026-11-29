<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/**
 * The only JSON shapes the app returns (spec 01):
 *   { "data": T }
 *   { "data": T[], "pagination": { page, pageSize, total, totalPages } }
 *   { "error": { code, message, details? }, "requestId": string }
 */
final class ApiResponse
{
    public static function ok(mixed $data, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse(['data' => $data], $status, $headers);
    }

    /** @param (callable(mixed): mixed)|null $map transforms each item before it is sent */
    public static function paginated(LengthAwarePaginator $paginator, ?callable $map = null): JsonResponse
    {
        $items = collect($paginator->items());

        return new JsonResponse([
            'data' => ($map ? $items->map($map) : $items)->values()->all(),
            'pagination' => [
                'page' => $paginator->currentPage(),
                'pageSize' => $paginator->perPage(),
                'total' => $paginator->total(),
                'totalPages' => $paginator->lastPage(),
            ],
        ]);
    }

    /** @param list<array{field: string, message: string}> $details */
    public static function error(
        string $code,
        string $message,
        int $status,
        string $requestId,
        array $details = [],
        array $headers = [],
    ): JsonResponse {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return new JsonResponse(['error' => $error, 'requestId' => $requestId], $status, $headers);
    }
}
