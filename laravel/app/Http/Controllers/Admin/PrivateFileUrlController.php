<?php

namespace App\Http\Controllers\Admin;

use App\Enums\StorageVisibility;
use App\Exceptions\Forbidden;
use App\Exceptions\NotFound;
use App\Exceptions\ValidationFailed;
use App\Http\Controllers\Controller;
use App\Models\StorageObject;
use App\Services\Storage\StorageService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Issues a short-lived signed link to a private file (spec 06). The permission needed depends on
 * what the file belongs to; an owner type with no entry below is refused (fails closed), so a new
 * kind of private file cannot become readable by accident.
 */
final class PrivateFileUrlController extends Controller
{
    /** owner_entity_type => the permission key that may read it (06-rbac §5.18). */
    private const PERMISSION_BY_OWNER = [
        'payment' => 'payment.view',
    ];

    public function __construct(private readonly StorageService $storage) {}

    public function __invoke(Request $request, string $objectId): JsonResponse
    {
        $object = StorageObject::query()->whereKey($objectId)->whereNull('deleted_at')->first() ?? throw new NotFound;

        if ($object->visibility !== StorageVisibility::PRIVATE) {
            throw ValidationFailed::withCode('NOT_A_PRIVATE_OBJECT', 'This file is public and has no private link.');
        }

        $permission = self::PERMISSION_BY_OWNER[(string) $object->owner_entity_type] ?? null;
        if ($permission === null || ! $request->user('admin')->can($permission)) {
            throw new Forbidden;
        }

        $ttl = (int) config('frabrilike.storage.private_url_ttl_seconds');

        return ApiResponse::ok([
            'url' => $this->storage->temporaryUrl($object, $ttl),
            'expiresAt' => now()->addSeconds($ttl)->toIso8601String(),
        ]);
    }
}
