<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AuditLogListRequest;
use App\Models\AuditLog;
use Illuminate\View\View;

/** Read-only audit trail, newest first, optionally filtered by entity type. */
final class AuditLogController extends Controller
{
    public function index(AuditLogListRequest $request): View
    {
        $entityType = $request->entityType();

        $logs = AuditLog::query()
            ->with('actor:id,user_identifier')
            ->when($entityType !== null, fn ($q) => $q->where('entity_type', $entityType))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($request->pageSize(), ['*'], 'page', $request->page())
            ->withQueryString();

        return view('admin.audit-logs.index', [
            'logs' => $logs,
            'entityType' => $entityType,
            'entityTypes' => AuditLog::query()->distinct()->orderBy('entity_type')->pluck('entity_type'),
        ]);
    }
}
