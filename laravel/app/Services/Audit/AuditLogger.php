<?php

namespace App\Services\Audit;

use App\Enums\ActorType;
use App\Models\AuditLog;
use App\Support\RequestId;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use InvalidArgumentException;

/**
 * The only way to write the audit log (spec 02). It can append and read; it has
 * no update or delete method, by design (database skill §2.4).
 *
 * Callers record only the field that changed in previous_value / new_value,
 * never whole customer records (no PII beyond the changed field).
 */
final class AuditLogger
{
    private const FIELDS = [
        'entity_type', 'entity_id', 'action', 'previous_value', 'new_value',
        'reason', 'actor_user_id', 'actor_type', 'request_id',
    ];

    /**
     * @param  array{entity_type: string, action: string, actor_type: ActorType|string, entity_id?: ?string,
     *     previous_value?: ?array, new_value?: ?array, reason?: ?string, actor_user_id?: ?string, request_id?: ?string}  $entry
     */
    public function append(array $entry): AuditLog
    {
        $unknown = array_diff(array_keys($entry), self::FIELDS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown audit field(s): '.implode(', ', $unknown));
        }

        $log = new AuditLog;
        $log->forceFill([
            'entity_type' => $entry['entity_type'],
            'entity_id' => $entry['entity_id'] ?? null,
            'action' => $entry['action'],
            'previous_value' => $entry['previous_value'] ?? null,
            'new_value' => $entry['new_value'] ?? null,
            'reason' => $entry['reason'] ?? null,
            'actor_user_id' => $entry['actor_user_id'] ?? null,
            'actor_type' => $entry['actor_type'] instanceof ActorType ? $entry['actor_type'] : ActorType::from($entry['actor_type']),
            // Defaults to the current request's id when one was assigned (spec 01).
            'request_id' => $entry['request_id'] ?? request()->attributes->get(RequestId::ATTRIBUTE),
        ])->save();

        return $log->refresh();
    }

    /** An entity's history, newest first. */
    public function forEntity(string $entityType, string $entityId, int $pageSize = 20, int $page = 1): LengthAwarePaginator
    {
        return AuditLog::query()
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($pageSize, ['*'], 'page', $page);
    }
}
