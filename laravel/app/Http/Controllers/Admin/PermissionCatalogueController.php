<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Auth\PermissionService;
use Illuminate\Http\JsonResponse;

/** The permission catalogue as JSON. It is reference data, not sensitive. */
final class PermissionCatalogueController extends Controller
{
    public function __invoke(PermissionService $permissions): JsonResponse
    {
        return response()->json(['data' => $permissions->listAll()->map(fn ($p) => [
            'key' => $p->key,
            'label' => $p->label,
            'adminTier' => $p->admin_tier->value,
            'managerTier' => $p->manager_tier->value,
            'isAdministrative' => (bool) $p->is_administrative,
        ])->values()]);
    }
}
